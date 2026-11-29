<?php

namespace App\Services\Legacy;

use App\Models\User;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;

/**
 * «کاربران CRM قدیمی»: the old operator CRM's users (rayan_crmoperator)
 * become CRM sales agents who log in with the same username and password.
 * The old CRM keeps passwords in plain text; here they are hashed. An
 * agent the sales manager already made with the same extension is linked,
 * not duplicated, and keeps their own password. Users already imported are
 * left alone, so a re-run never undoes changes made in the CRM.
 */
class LegacyOperatorImporter
{
    public function __construct(private readonly LegacyGateway $legacy) {}

    /** @return array{read: int, created: int, linked: int, skipped: array<string, string>, last_id: int} */
    public function import(): array
    {
        $this->legacy->ensureEnabled();
        $rows = $this->legacy->get($this->legacy->table('rayan_crmoperator')
            ->select(['id', 'username', 'password', 'name', 'family', 'exten', 'active'])->orderBy('id'));

        $stats = ['read' => $rows->count(), 'created' => 0, 'linked' => 0, 'skipped' => [], 'last_id' => (int) ($rows->last()->id ?? 0)];

        DB::transaction(function () use ($rows, &$stats) {
            foreach ($rows as $row) {
                $username = mb_substr(trim((string) $row->username), 0, 64);
                $exten = mb_substr(trim((string) $row->exten), 0, 16) ?: null;
                $label = $username !== '' ? $username : '#'.$row->id;

                if (User::query()->where('legacy_operator_id', $row->id)->exists()) {
                    continue; // imported before
                }

                $byExten = $exten !== null ? User::query()->where('exten', $exten)->whereNull('legacy_operator_id')->first() : null;
                if ($username !== '' && User::query()->where('username', $username)->when($byExten, fn ($q) => $q->whereKeyNot($byExten->id))->exists()) {
                    $stats['skipped'][$label] = 'نام کاربری تکراری است';

                    continue;
                }

                if ($byExten !== null) {
                    $byExten->forceFill(['legacy_operator_id' => (int) $row->id, 'username' => $byExten->username ?? ($username ?: null)])->save();
                    $stats['linked']++;

                    continue;
                }

                if ($username === '' || trim((string) $row->password) === '') {
                    $stats['skipped'][$label] = 'نام کاربری یا رمز ندارد';

                    continue;
                }

                if ($exten !== null && User::query()->where('exten', $exten)->exists()) {
                    $stats['skipped'][$label] = "ساخته شد بدون داخلی؛ داخلی {$exten} مال کاربر دیگری است";
                    $exten = null;
                }

                $active = (int) $row->active === 1;
                $user = User::query()->forceCreate([
                    'name' => trim($row->name.' '.$row->family) ?: $username,
                    'username' => $username,
                    'password' => (string) $row->password, // the "hashed" cast hashes it
                    'exten' => $exten,
                    'legacy_operator_id' => (int) $row->id,
                    'is_active' => $active,
                    'may_receive_referrals' => $active,
                ]);
                $user->assignRole(Roles::SALES_AGENT);
                $stats['created']++;
            }
        });

        return $stats;
    }
}
