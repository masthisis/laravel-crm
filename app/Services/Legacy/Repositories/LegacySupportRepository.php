<?php

namespace App\Services\Legacy\Repositories;

use App\Models\CrmCodeList;
use App\Services\Legacy\LegacyGateway;

/** Site/app support tickets (rayan_ticket_group + _sub) and canned answers. */
class LegacySupportRepository
{
    public function __construct(private readonly LegacyGateway $legacy) {}

    /** @return list<array<string, mixed>> newest first, each with its conversation */
    public function ticketsForUser(int $userId, int $limit = 10): array
    {
        $tickets = $this->legacy->get($this->legacy->table('rayan_ticket_group')
            ->select(['id', 'date', 'date_update', 'subject', 'departmentsupport', 'status', 'priority_id', 'course_id'])
            ->where('user_id', $userId)->orderByDesc('id')->limit(min($limit, 50)));
        if ($tickets->isEmpty()) {
            return [];
        }

        $departments = $this->departments();
        $messages = $this->legacy->get($this->legacy->table('rayan_ticket_sub')
            ->select(['id', 'ticket_id', 'date', 'message', 'response', 'admin', 'admin_id'])
            ->whereIn('ticket_id', $tickets->pluck('id')->all())->orderBy('id'))
            ->groupBy('ticket_id');

        return $tickets->map(fn (object $t) => [
            'id' => (int) $t->id,
            'subject' => $t->subject ?: 'بدون موضوع',
            'department' => $departments[(int) $t->departmentsupport] ?? '—',
            'status' => (int) $t->status,
            'status_label' => CrmCodeList::label('ticket_status', (int) $t->status, (string) $t->status),
            'waiting' => in_array((int) $t->status, CrmCodeList::codes('ticket_status_waiting'), true),
            'priority' => CrmCodeList::label('ticket_priority', (int) $t->priority_id),
            'date' => $t->date,
            'messages' => ($messages[$t->id] ?? collect())->map(fn (object $m) => [
                'from_admin' => (string) $m->admin === '1',
                // Support replies live in `response` (stored as HTML), customer messages in `message`.
                'text' => trim(strip_tags(html_entity_decode((string) ((string) $m->admin === '1' ? $m->response : $m->message)))),
                'date' => $m->date,
            ])->values()->all(),
        ])->all();
    }

    public function ticket(int $id): ?object
    {
        return $this->legacy->first($this->legacy->table('rayan_ticket_group')->select(['id', 'user_id', 'status'])->where('id', $id));
    }

    /** @return array<int, string> */
    public function departments(): array
    {
        return $this->legacy->get($this->legacy->table('rayan_departmentsupport')->select(['id', 'name']))
            ->mapWithKeys(fn (object $d) => [(int) $d->id => (string) $d->name])->all();
    }

    /** @return array<int, array{name: string, content: string}> «پاسخ آماده» */
    public function cannedAnswers(): array
    {
        return $this->legacy->get($this->legacy->table('rayan_defaultmessage')->select(['id', 'name', 'content'])->orderBy('id')->limit(200))
            ->mapWithKeys(fn (object $d) => [(int) $d->id => ['name' => (string) $d->name, 'content' => (string) $d->content]])->all();
    }
}
