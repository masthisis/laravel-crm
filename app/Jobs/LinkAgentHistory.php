<?php

namespace App\Jobs;

use App\Services\Intake\PollLegacyService;
use App\Services\Legacy\LegacyGateway;
use App\Services\Legacy\LegacyReferenceSync;
use App\Services\Legacy\LegacyReferralImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * An agent got an extension (old CRM users import, or «داخلی» set by hand)
 * after the history was imported: link their old referrals (assignments,
 * owner), their discount codes and call-queue rows to them, so their
 * boards, conversion report and commission are complete at once.
 */
class LinkAgentHistory implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $exten)
    {
        $this->afterCommit();
    }

    public function handle(LegacyReferralImporter $referrals, LegacyGateway $legacy, PollLegacyService $poll, LegacyReferenceSync $reference): void
    {
        $referrals->linkExten($this->exten);

        if ($legacy->enabled()) {
            $poll->syncDiscounts(); // codes owned via rayan_crmoperator → this agent
            $reference->relinkOncalls();
        }
    }
}
