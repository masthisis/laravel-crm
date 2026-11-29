<?php

namespace App\Services\Legacy;

use InvalidArgumentException;

/**
 * Every legacy table that produces leads, defined once. The copy tool
 * and the poller both read from here (spec 05 §7, 03 §4).
 */
class LegacyLeadRegistry
{
    /** @return array<string, LegacyLeadTable> */
    public function all(): array
    {
        $tables = [
            new LegacyLeadTable('starttraining', 'rayan_starttraining', 'starttraining',
                payload: ['category' => 'category', 'verified' => 'status'], subSource: 'category'),
            new LegacyLeadTable('ask', 'rayan_ask', 'ask',
                payload: ['learning' => 'learning', 'datingtime' => 'datingtime']),
            new LegacyLeadTable('lead_from_admin', 'rayan_lead_from_admin', 'lead_from_admin',
                payload: ['lead_type' => 'lead_type', 'from_user' => 'from_user', 'created_by' => 'user_id'],
                user: null, capturedAt: 'created_at', subSource: 'lead_type'),
            new LegacyLeadTable('requestcall', 'rayan_requestcall', 'requestcall',
                payload: ['verified' => 'status', 'comment' => 'commentss'], family: 'family'),
            new LegacyLeadTable('consult_users', 'rayan_consult_users', 'consult_users',
                payload: ['consult_main' => 'consult_main', 'consult_sub' => 'consult_sub', 'consult_type' => 'consult_type', 'consult_status' => 'consult_status']),
            new LegacyLeadTable('webinar', 'rayan_webinar_users', 'webinar',
                payload: ['webinar_id' => 'webinar_id', 'new_user' => 'new_user'],
                phone: null, name: null, capturedAt: 'created_at'),
            new LegacyLeadTable('campaign', 'rayan_campaign', 'campaign',
                payload: ['page' => 'page'], subSource: 'page'),
            new LegacyLeadTable('oncalls', 'rayan_oncalls', 'oncalls',
                payload: ['category' => 'category', 'call_status' => 'status', 'operator_id' => 'operator_id'],
                name: null, subSource: 'category'),
            new LegacyLeadTable('authexchange', 'rayan_authexchange', 'authexchange',
                payload: ['descriptions' => 'descriptions', 'status' => 'status']),
        ];

        return array_column(array_map(fn (LegacyLeadTable $t) => [$t->key, $t], $tables), 1, 0);
    }

    public function get(string $key): LegacyLeadTable
    {
        return $this->all()[$key] ?? throw new InvalidArgumentException("آداپتور ناشناخته: {$key}");
    }
}
