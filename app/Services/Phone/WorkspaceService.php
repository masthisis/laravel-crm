<?php

namespace App\Services\Phone;

use App\Models\CrmNote;
use App\Models\CrmNoteReply;
use App\Models\CrmOncall;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Models\User;
use App\Services\Customers\CustomerIdentityResolver;
use App\Support\Jalali;
use App\Support\Persian;
use App\Support\PhoneNormalizer;
use App\Support\Roles;

/**
 * Operator workspace actions (spec 04 §3.3, §3.5, §3.7): notes with
 * replies, call-queue outcomes (which write a call-status note), and the
 * SMS sender the legacy UI never had (bug 11 #11 fixed).
 */
class WorkspaceService
{
    /**
     * Add a note (POST add_new_ticket per 04 §3.3). It attaches to a lead: the explicit one from a lead context
     * (board card, lead page), else the lead of the customer's phones, else none.
     */
    public function addNote(int $customerId, User $operator, string $subject, string $content, ?int $departmentId = null, ?int $categoryId = null, int $status = CrmNote::STATUS_NOTE, ?int $leadContactId = null, ?int $referralId = null): CrmNote
    {
        $leadContactId ??= $this->leadFor($customerId)?->id;

        $note = CrmNote::create([
            'customer_id' => $customerId,
            'lead_contact_id' => $leadContactId,
            'crm_referral_id' => $referralId,
            'operator_id' => $operator->id,
            'subject' => mb_substr($subject, 0, 255),
            'department_id' => $departmentId,
            'category_id' => $categoryId,
            'status' => $status,
            'ticket_number' => random_int(10000000, 99999999),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->reply($note, $operator, $content);

        return $note;
    }

    private function leadFor(int $customerId): ?LeadContact
    {
        $c = Customer::query()->find($customerId, ['id', 'phone', 'phone2', 'phone3']);
        if ($c === null) {
            return null;
        }

        return LeadContact::forPhones(array_map(fn ($p) => PhoneNormalizer::canonical($p), [$c->phone, $c->phone2, $c->phone3]), $c->id);
    }

    /**
     * «یادداشت‌های لید» for the note dialogs: this lead's notes, newest first (own for agents, everyone's for
     * admins, with the author), the first message trimmed. Two queries.
     *
     * @return list<array{id: int, subject: string, text: string, when: string, author?: string}>
     */
    public function leadNotes(User $viewer, ?int $leadContactId, int $limit = 20): array
    {
        if ($leadContactId === null) {
            return [];
        }
        $admin = Roles::isAdmin($viewer);

        return CrmNote::query()->where('lead_contact_id', $leadContactId)->visibleTo($viewer)
            ->select('crm_notes.id', 'crm_notes.subject', 'crm_notes.created_at', 'crm_notes.operator_id')
            ->addSelect(['first_message' => CrmNoteReply::query()->select('message')->whereColumn('crm_note_id', 'crm_notes.id')->orderBy('id')->limit(1)])
            ->when($admin, fn ($q) => $q->with('operator:id,name'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (CrmNote $n) => array_filter([
                'id' => $n->id,
                'subject' => $n->subject,
                'text' => mb_strimwidth((string) $n->first_message, 0, 300, '…'),
                'when' => Persian::toPersian(Jalali::format($n->created_at, 'Y/m/d H:i')),
                'author' => $admin ? ($n->operator?->name ?? '—') : null,
            ], fn ($v) => $v !== null))->all();
    }

    /** Reply to a note (04 §3.3 note view) — no debug dumps (11 #14). */
    public function reply(CrmNote $note, User $operator, string $message): CrmNoteReply
    {
        $note->fill(['updated_at' => now()])->save();

        return CrmNoteReply::create([
            'crm_note_id' => $note->id,
            'operator_id' => $operator->id,
            'message' => $message,
            'created_at' => now(),
        ]);
    }

    /**
     * Record a call-queue outcome (add_status_oncalls per 04 §3.7): a
     * call-status note (status 2) plus the queue row status update.
     */
    public function recordOutcome(CrmOncall $oncall, User $operator, int $statusId, string $content): void
    {
        // The note hangs on the customer row of this phone (created on first use); a malformed phone gets no note.
        $customer = app(CustomerIdentityResolver::class)->ensureForPhone($oncall->phone, $operator->id);
        if ($customer !== null) {
            $this->addNote(
                leadContactId: LeadContact::forPhones([PhoneNormalizer::canonical($oncall->phone)])?->id,
                customerId: $customer->id,
                operator: $operator,
                subject: 'وضعیت تماس',
                content: $content !== '' ? $content : ('نتیجه تماس: '.$statusId),
                status: CrmNote::STATUS_CALL_NOTE,
            );
        }

        $oncall->fill(['status' => $statusId])->save();
    }
}
