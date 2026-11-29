# Architecture

The CRM replaces the legacy operator CRM (`/crm`), LeadService and
CustomerService of the ARM Invest platform. The legacy behaviour it
reproduces is specified in `crm-laravel-docs/` (cited below as "spec NN").

## 1. Stack

```
┌────────────┐   ┌──────────────────────────────────────────────┐
│   nginx    │──▶│  PHP-FPM  Laravel 12 + Filament 3            │
└────────────┘   │  ├── Admin panel /admin  (مدیر فروش, مدیر CRM) │
                 │  ├── Agent panel /agent  (کارشناس فروش,       │
┌────────────┐   │  │                        کارشناس پشتیبانی)  │
│ PostgreSQL │◀──│  ├── API /api/leads, /api/events, /api/pbx    │
│ (CRM data) │   │  └── scheduler: poll, purchase sync, digest  │
└────────────┘   └──────┬──────────────────────┬────────────────┘
                        │ read-only            │ HTTP
                 ┌──────▼───────┐       ┌──────▼─────────────┐
                 │ legacy MariaDB│      │ PWA (arm-invest)   │
                 │ alireza3_new  │      │ /impersonation/... │
                 └───────────────┘      └────────────────────┘
```

## 2. Where leads come from

Only from sources the managers set (spec 05 §2–3):

1. **Adapters (automatic)**: the nine legacy lead tables
   (`LegacyLeadRegistry`), polled by `crm:poll-legacy` and copied once by
   `crm:copy-legacy-leads`; signed events on `/api/events`; webhook and
   embedded-form integrations on `/api/leads`; the external-DB sync.
2. **File import** («ورود از فایل») into an existing source.
3. **«لید جدید»**: one lead typed into an existing source.

Every path ends in `LeadCaptureService::capture()`: one contact per
canonical phone (`lead_contacts`), one entry per submission
(`lead_entries`, idempotent on `(source, origin_ref)`). There is no
segment builder: picking arbitrary users as leads is deliberately not
possible. A future marketing service will be one more adapter.

`LegacyLeadPurchaseSync` copies what each lead bought from the legacy
orders onto `lead_contacts` (on every paid invoice event, and nightly
via `crm:sync-lead-purchases`), so lists and conversion read local columns.

## 3. ارجاع (assignment) and the agent's work

`ReferralService` (spec 05 §5): per source, single or round robin, a
30-day duplicate check unless forced, one transaction writing the
referral (`crm_referrals`, the agent's «ارجاع روز»), the assignment
history (`lead_assignments`) and the contact's owner. Agents are notified
in the panel. Deactivating an agent hands their open referrals to others
or releases them (`handOver`).

## 4. The legacy data service (`app/Services/Legacy`)

The only code allowed to touch the legacy DB (a unit test enforces it).

| Class | Job |
|---|---|
| `LegacyGateway` | Connection, on/off switch, `SET STATEMENT max_statement_time` on every read (MariaDB error 1969 → `LegacyQueryTimeout`), writes on the separate `legacy_write` connection |
| `LegacyLeadRegistry`, `LegacyLeadTable` | The legacy lead tables and their column maps, defined once |
| `LegacyCursorReader` | Id-cursor pages and status windows read to the end by (update time, id) |
| `LegacyLeadReader` | Lead tables → normalized records (shared by copy and poll) |
| `Repositories\*` | Users (safe columns, phone in any notation), commerce, products (cached, no CRUD), subscriptions, support tickets, app activity, operators |

Callers own their cursors and never advance one on a timeout.

## 5. پرونده مشتری (spec 07)

`CustomerFileService` composes the legacy repositories with the CRM's own
notes, calls, referrals, lead sources and audit log; one page per panel
(`ShowsCustomerFile`) with lazily loaded tabs, each failing on its own.
Actions, each a permission and each written to `customer_admin_log`:
edit user, pay installment, reply to ticket (`LegacyCustomerWriter`), and
«ورود به‌جای کاربر» through the PWA's own link API (`PwaImpersonationClient`).

## 6. Roles and money

| | مدیر فروش | مدیر CRM | کارشناس فروش / پشتیبانی |
|---|---|---|---|
| Panel | admin | admin | agent |
| Lead list, «لید جدید», ورود از فایل, ارجاع | yes | yes | — (own «ارجاع روز») |
| Sources, commission %, integrations, users | yes | no | no |
| گزارش نرخ تبدیل | all agents | all agents | own |
| Sales and پورسانت | per agent, per lead source, «جمع کل» | no | own only |
| پرونده مشتری | all actions | view, impersonate | view, impersonate, ticket reply; amounts only for own customers |

Permissions are seeded by `RolesAndPermissionsSeeder` and checked with
`can()` in every screen and inside the writers. Money exists only as
agent-attributed sales (`commission_earnings`, `AgentSalesReport`); no
screen sums the platform's income.

## 7. Testing

Pest, sqlite in memory by default; the suite also passes on PostgreSQL.
`Tests\Concerns\UsesLegacyDatabase` gives the legacy connection a sqlite
double built from `tests/Fixtures/legacy_schema.php` (column lists of the
real legacy tables). Run inside the app container:

```
docker compose exec -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: -e APP_ENV=testing \
  -e QUEUE_CONNECTION=sync -e SESSION_DRIVER=array -e CACHE_STORE=array app php artisan test
```

The container's own `DB_*` variables point at the dev database; without
these overrides `RefreshDatabase` wipes it.
