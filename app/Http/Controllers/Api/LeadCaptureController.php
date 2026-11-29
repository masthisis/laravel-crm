<?php

namespace App\Http\Controllers\Api;

use App\Enums\IntegrationDriver;
use App\Models\LeadIntegration;
use App\Services\Capture\CaptureChannelRegistry;
use App\Services\Capture\CaptureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class LeadCaptureController extends Controller
{
    public function __construct(
        protected CaptureChannelRegistry $registry,
        protected CaptureService $capture,
    ) {}

    /**
     * Embeddable lead form (rendered inside an iframe on external
     * sites, e.g. a blog article with a consultation form).
     */
    public function show(LeadIntegration $integration)
    {
        abort_unless($integration->is_active, 404);
        // Only form_embed integrations accept a token-less (id-only) post; a webhook form could never be submitted.
        abort_unless($integration->driver === IntegrationDriver::FormEmbed, 404);

        // The form posts to /api/leads, which has no session: the outcome comes back in the redirect URL.
        return view('embed.lead-form', [
            'integration' => $integration,
            'submitted' => request()->boolean('submitted'),
            'failed' => request()->boolean('error'),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $integration = $this->resolveIntegration($request);

        if ($integration === null || ! $integration->is_active) {
            return $this->respond($request, 404, ['message' => 'توکن یکپارچه‌سازی نامعتبر یا غیرفعال است.']);
        }

        $channel = $this->registry->for($integration->driver);

        try {
            $validated = $request->validate($channel->rules());
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                throw $e;
            }

            return $this->respond($request, 422, []); // the browser form shows a generic error (no session for the field errors)
        }

        $outcome = $this->capture->capture($integration, $channel->mapPayload($validated, $integration));

        return $this->respond($request, $outcome['status'], $outcome['payload']);
    }

    protected function resolveIntegration(Request $request): ?LeadIntegration
    {
        $token = $request->input('token')
            ?? $request->header('X-Integration-Token')
            ?? $this->bearerToken($request);

        if (blank($token)) {
            // Embedded forms identify by id: the form URL is public, so
            // the id carries no additional secret (tokens are hashed at
            // rest and only form_embed integrations resolve this way).
            $integrationId = $request->input('integration_id');

            if ($integrationId !== null) {
                return LeadIntegration::query()
                    ->whereKey($integrationId)
                    ->where('driver', IntegrationDriver::FormEmbed->value)
                    ->first();
            }

            return null;
        }

        return LeadIntegration::query()->where('token', hash('sha256', (string) $token))->first();
    }

    protected function bearerToken(Request $request): ?string
    {
        $header = $request->header('Authorization');

        if ($header !== null && str_starts_with($header, 'Bearer ')) {
            return substr($header, 7);
        }

        return null;
    }

    protected function respond(Request $request, int $status, array $payload): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json($payload, $status);
        }

        $integration = $this->resolveIntegration($request);

        return redirect()->route('leads.embed-form', [
            'integration' => $integration->id ?? (int) $request->input('integration_id'),
            ...($status < 300 ? ['submitted' => 1] : ['error' => 1]),
        ]);
    }
}
