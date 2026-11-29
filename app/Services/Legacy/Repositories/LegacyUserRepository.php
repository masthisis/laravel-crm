<?php

namespace App\Services\Legacy\Repositories;

use App\Services\Legacy\LegacyGateway;
use App\Support\PhoneNormalizer;

/**
 * rayan_users: site/app accounts. Only safe columns are read — never
 * password, tokens or bank details.
 */
class LegacyUserRepository
{
    /** Columns پرونده مشتری and the lead tools may show. */
    public const COLUMNS = [
        'id', 'name', 'family', 'phone', 'phone2', 'phone3', 'email', 'date', 'lastlogin',
        'status', 'blocked', 'kyc', 'operator_id', 'crm_id', 'reminder', 'telegram_id',
        'add_from', 'codemelli', 'support_id', 'support_date', 'support_days',
        'wallet', 'wallet_referral', 'price_credit', 'stock_credit', 'crypto_credit',
    ];

    private const PHONE_COLUMNS = ['phone', 'phone2', 'phone3'];

    public function __construct(private readonly LegacyGateway $legacy) {}

    public function findById(int $id): ?object
    {
        return $this->legacy->first($this->legacy->table('rayan_users')->select(self::COLUMNS)->where('id', $id));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, object> keyed by id
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }

        return $this->legacy->get($this->legacy->table('rayan_users')->select(self::COLUMNS)->whereIn('id', $ids))
            ->keyBy(fn (object $u) => (int) $u->id)->all();
    }

    /**
     * Every account that has this mobile in phone, phone2 or phone3, in
     * any stored notation (spec 01 §1.1). Point lookups per column; an
     * invalid number queries nothing.
     *
     * @return list<object>
     */
    public function findAllByPhone(?string $raw): array
    {
        $canonical = PhoneNormalizer::canonical($raw);
        if ($canonical === null) {
            return [];
        }

        $found = [];
        foreach (self::PHONE_COLUMNS as $column) {
            $rows = $this->legacy->get($this->legacy->table('rayan_users')->select(self::COLUMNS)
                ->whereIn($column, PhoneNormalizer::variants($canonical))->limit(5));
            foreach ($rows as $row) {
                $found[(int) $row->id] = $row;
            }
        }

        return array_values($found);
    }

    /** The one account for this phone; null when none or ambiguous. */
    public function findByPhone(?string $raw): ?object
    {
        $users = $this->findAllByPhone($raw);

        return count($users) === 1 ? $users[0] : null;
    }

    /**
     * Search by mobile, by the first digits of a mobile (4+), or by name
     * (2+ characters) — spec 07 §1. At most $limit rows.
     *
     * @return list<object>
     */
    public function search(string $term, int $limit = 20): array
    {
        $term = trim(strtr($term, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]));
        $limit = min(max($limit, 1), 20);

        if (PhoneNormalizer::canonical($term) !== null) {
            return array_slice($this->findAllByPhone($term), 0, $limit);
        }

        $query = $this->legacy->table('rayan_users')->select(self::COLUMNS)->limit($limit);

        if (ctype_digit($term) && strlen($term) >= 4) {
            // Phones are stored as 912… mostly, some as 0912… (spec 01 §1.1).
            $digits = ltrim($term, '0');

            return $this->legacy->get($query->where(fn ($q) => $q->where('phone', 'like', $digits.'%')->orWhere('phone', 'like', '0'.$digits.'%')))->all();
        }

        if (mb_strlen($term) < 2) {
            return [];
        }

        // shortcut: family LIKE is not indexed (legacy has FULLTEXT on family); the statement limit caps it — switch to MATCH() if it times out in production.
        return $this->legacy->get($query->where(fn ($q) => $q
            ->where('name', 'like', $term.'%')
            ->orWhere('family', 'like', $term.'%')))->all();
    }
}
