<?php

namespace App\Services\Capture;

use App\Models\LeadIntegration;
use App\Services\Leads\CaptureResult;
use App\Services\Leads\LeadCaptureService;

/**
 * Leads arriving through an integration (webhook, embedded form): the
 * channel maps the payload, the one capture path stores it as an entry
 * of the integration's source (spec 05 §3). A number that comes back is
 * a new entry of the same contact ("returning"), never a second lead.
 */
class CaptureService
{
    public function __construct(private readonly LeadCaptureService $leads) {}

    /**
     * @param  array<string, mixed>  $attributes  channel-mapped: name, phone, email, notes, meta
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function capture(LeadIntegration $integration, array $attributes): array
    {
        $result = $this->leads->capture($integration->source, [
            'phone' => $attributes['phone'] ?? null,
            'name' => $attributes['name'] ?? null,
            'payload' => array_filter([
                'email' => $attributes['email'] ?? null,
                'comment' => $attributes['notes'] ?? null,
                ...($attributes['meta'] ?? []),
            ], fn ($v) => $v !== null && $v !== ''),
        ]);

        return match ($result->status) {
            CaptureResult::CAPTURED => ['status' => 201, 'payload' => ['message' => 'سپاس‌گزاریم! به‌زودی با شما تماس می‌گیریم.', 'data' => ['id' => $result->entryId]]],
            CaptureResult::RETURNING, CaptureResult::ALREADY_CAPTURED => ['status' => 200, 'payload' => ['message' => 'درخواست شما ثبت شد. به‌زودی با شما تماس می‌گیریم!', 'data' => ['id' => $result->entryId, 'returning' => true]]],
            // Stored flagged (leads are never dropped), but the sender must know.
            CaptureResult::INVALID_PHONE => ['status' => 422, 'payload' => ['message' => 'شماره موبایل معتبر نیست.', 'errors' => ['phone' => ['شماره موبایل معتبر نیست.']]]],
            default => ['status' => 422, 'payload' => ['message' => 'این منبع لید ورودی نمی‌پذیرد.']],
        };
    }
}
