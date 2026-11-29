<?php

namespace App\Services\Customers;

use App\Models\CrmCodeList;
use App\Models\CustomerAdminLog;
use App\Models\User;
use App\Services\Legacy\LegacyGateway;
use Illuminate\Database\ConnectionInterface;

/**
 * The CRM's only write to the legacy DB: the ticket reply on پرونده مشتری
 * (spec 07 §4). Editing users, passwords and installments is not part of
 * the CRM. Every write lands in customer_admin_log; the permission is
 * checked here as well as in the UI.
 */
class LegacyCustomerWriter
{
    /** Labels for customer_admin_log rows; edit and installment_pay remain for older log rows. */
    public const ACTION_LABELS = [
        'edit' => 'ویرایش اطلاعات',
        'installment_pay' => 'ثبت پرداخت قسط',
        'ticket_reply' => 'پاسخ به تیکت پشتیبانی',
        'impersonate' => 'ورود به‌جای کاربر',
    ];

    private const TICKET_REPLY_MAX = 5000;

    public function __construct(
        private readonly LegacyGateway $legacy,
    ) {}

    /** The write connection is deliberately unconfigured (read-only) until it has credentials. */
    public static function enabled(): bool
    {
        return LegacyGateway::writeConfigured();
    }

    /**
     * Reply to a support ticket and/or set its status. The text is
     * HTML-escaped because the PWA prints replies as HTML. No SMS or
     * Telegram is sent (they are off in legacy too).
     *
     * @return array<string, mixed>
     */
    public function replyTicket(User $admin, int $ticketId, string $text, int $status, ?string $ip = null, ?string $userAgent = null): array
    {
        if (! $admin->can('customers.ticket_reply')) {
            throw CustomerActionRefused::forbidden();
        }
        if (CrmCodeList::label('ticket_status', $status) === null) {
            throw new CustomerActionRefused('وضعیت تیکت را انتخاب کنید.', 422);
        }

        $text = trim(str_replace("\r\n", "\n", $text));
        if (mb_strlen($text) > self::TICKET_REPLY_MAX) {
            throw new CustomerActionRefused('متن پاسخ طولانی‌تر از حد مجاز است.', 422);
        }

        return $this->legacy->write(function (ConnectionInterface $db) use ($admin, $ticketId, $text, $status, $ip, $userAgent) {
            $ticket = $db->table('rayan_ticket_group')->select(['id', 'user_id', 'status'])->where('id', $ticketId)->lockForUpdate()->first()
                ?? throw new CustomerActionRefused('تیکت پیدا نشد.', 404);

            if ($text === '' && $status === (int) $ticket->status) {
                throw new CustomerActionRefused('متن پاسخ را بنویسید یا وضعیت تیکت را تغییر دهید.', 422);
            }

            if ($text !== '') {
                $db->table('rayan_ticket_sub')->insert([
                    'ticket_id' => (int) $ticket->id,
                    'user_id' => (int) $ticket->user_id,
                    'response' => htmlspecialchars($text, ENT_QUOTES, 'UTF-8'),
                    'admin_id' => $admin->id,
                    'admin' => 1,
                    'ip' => $ip,
                    'useragent' => $userAgent !== null ? mb_substr($userAgent, 0, 500) : null,
                ]);
            }
            $db->table('rayan_ticket_group')->where('id', $ticket->id)->update(['status' => $status]);

            $details = ['ticket_id' => (int) $ticket->id, 'status' => [(int) $ticket->status, $status], 'replied' => $text !== ''];
            $this->audit($admin, (int) $ticket->user_id, 'ticket_reply', $details, $ip);

            return $details;
        });
    }

    /** @param  array<string, mixed>  $details */
    public function audit(User $admin, int $userId, string $action, array $details, ?string $ip): void
    {
        CustomerAdminLog::query()->create([
            'admin_id' => $admin->id,
            'customer_id' => $userId,
            'action' => $action,
            'details' => $details,
            'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null,
        ]);
    }
}
