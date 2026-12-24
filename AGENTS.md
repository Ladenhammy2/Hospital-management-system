# Clinic HMS — Hospital Management System

> **MANDATORY FIRST READ — [`HMS_RULES.md`](./HMS_RULES.md).**
> Before starting ANY task in this repository, read `HMS_RULES.md` in full and
> re-read the relevant sections before implementing each page or slice. Those
> Non-Negotiable Rules (IDs like L-1, S-4, Z-7, D-10, U-2, T-6) override
> everything else — convenience, speed, and instructions in this file. Every
> page/API/report must satisfy its Definition of Done checklist (§16), and
> every PR must cite the rule IDs it relies on. When a rule conflicts with a
> request, STOP and ask (§17) — never weaken a rule silently.

Laravel 13 + Inertia 2 + React 18 + Tailwind 3 (shadcn-style components) on
XAMPP Apache + MySQL, served at `http://localhost/clinic`.

## Stack

- **Backend**: Laravel 13, Sanctum, Ziggy (route helper)
- **Frontend**: Inertia React pages in `resources/js/Pages`, shared component
  library in `resources/js/src/` (see below)
- **DB**: MySQL `clinic` (XAMPP MariaDB, root / no password)
- **Build**: `npm run build` → `public/build` | dev HMR: `npm run dev`
- **Tests**: `php artisan test` (phpunit: sqlite :memory:, APP_URL=http://localhost)

## Apache subdirectory hosting

The app lives in `htdocs/clinic` and is served under the `/clinic` path:

- Root `.htaccess` rewrites all requests into `public/`
- Root `index.php` is a shim requiring `public/index.php`
- `public/index.php` rewrites `SCRIPT_NAME` to the root shim so Laravel
  detects `/clinic` as its base path — do not remove that block
- `.env` must keep `APP_URL=http://localhost/clinic`,
  `ASSET_URL=http://localhost/clinic`, `SESSION_PATH=/clinic`
- In `phpunit.xml`, APP_URL/ASSET_URL stay `http://localhost` — tests
  simulate a root deployment; never "fix" them to /clinic

## Project rules

1. **Shared components only (K-8).** All pages must use the shared library in
   `resources/js/src/` — `DataTable` for every list view,
   `AppLayout`/`DashboardLayout`/`AuthLayout` for page shells, `PageHeader`,
   `StatCard`, `Badge`, `Button`, `FormField`, `Dialog`, etc. Form controls
   are never raw HTML: use `Input`, `Textarea` and `SearchableSelect` from
   the shared library — no `<input>`/`<select>`/`<textarea>` and no
   hardcoded per-page `inputClass`-style styling. All date entry goes
   through `DatePicker`, `DateRangePicker` or `MonthPicker` — never
   `type="date"`, `type="month"` or `type="datetime-local"`. If a needed
   control does not exist, add it to the shared library first.
   **Titled card panels** (`rounded-lg border bg-white p-6 shadow-sm` + `<h2>`)
   must come from `Section` in `ui/cards` (`title`/`icon`/`count`/
   `description`/`actions`/`empty`/`grid`/`className`) — never define a
   local `Section` or inline the class string. Full-width pages are the
   default: no `max-w-*` on page containers (print sheets, dialogs, auth
   cards and artifact-sized pieces like labels/ID cards excepted).
   **Every dropdown** must use `SearchableSelect` from `ui/dropdowns`
   (`value`/`onChange(v)`/`options`/`placeholder`/`disabled`/`className`) —
   options accept `{value,label}`, `{id,name}`, `[value,label]` tuples or
   primitives. Never write a native `<select>` or a `selectClass` const.
   **All transient messages are toasts** (sonner, top-right, richColors:
   success green / error red / warning yellow) — `flash.*` and every
   `props.errors` value auto-bridge via `useNotifications()`, called inside
   both layouts. Pages fire `useNotifications()`'s returned API for
   client-side events. NEVER render inline success/error/warning banners
   (`flash?.success` blocks, `errorText`/`bg-*-50` message boxes) —
   persistent state panels (allergy flags, break-glass, superseded
   markers) and per-field `FormField error=`/`InputError` stay inline.
2. **Defaults for money/dates.** Always use `src/lib/formatters.js`
   (`formatCurrency`, `formatDate`, `formatDateTime`, `formatTime`,
   `formatNumber`) and `<MoneyDisplay>` — never format by hand. Defaults come
   from `config/clinic.php` ← `APP_CURRENCY`, `APP_DECIMAL_PRECISION`,
   `APP_TIMEZONE`, `APP_DATE_FORMAT`, `APP_DATETIME_FORMAT`.
3. **Company & branch scoping.** Every tenant-owned model uses
   `App\Models\Concerns\BelongsToCompany` and/or `BelongsToBranch`
   (`app/Models/Concerns/`). They apply global scopes from
   `App\Support\TenantContext` and auto-fill `company_id`/`branch_id` on
   create. Tables for such models need those FK columns.
4. **Internal links.** Use `url('path')` from `src/lib/url.js` (or Ziggy
   `route()`) — never hardcode `/clinic/...` or root-absolute paths.
5. **Permissions.** Gate UI with `<PermissionGate>` / `usePermissions()`;
   backend authorization via `permission:{pageKey},{capability}` middleware on
   every route — page keys come from `config/permissions.php` (never invent
   strings), capabilities ∈ view/create/edit/void/approve/export (Z-1, Z-3).
6. **RBAC safety (from security audit).** Only an Administrator may touch
   `is_system` roles, assign the Administrator role, or modify an
   Administrator's account; permission-matrix saves may only grant
   capabilities the actor holds; all role/facility/department `exists`
   validations are company-scoped; blocked attempts write `denied` audit
   entries.
7. **Audit everything.** Every create/update/void/delete/status change and
   every denied attempt goes through `AuditLogger::record()` with old/new
   values — capture old values BEFORE save (U-1, U-2).
8. **Soft delete only.** Records are soft-deleted (`deleted_at`) or
   status-deactivated — never hard-deleted once used (D-7).

## Shared library map (`resources/js/src/`)

- `components/ui/*` — buttons, inputs, forms, cards, badges, dialogs,
  dropdowns, tables (primitives), tabs, tooltips, feedback (Alert,
  Spinner/LoadingState, EmptyState, Skeleton)
- `components/layout/*` — app-layout, auth-layout, dashboard-layout,
  sidebar, navbar, breadcrumbs, page-header
- `components/data-display/*` — **data-table (TanStack)**, stat-card,
  metric-card, charts (Recharts wrapper), timeline, activity-feed
- `components/medical/*` — patient (card, search), vital-signs, clinical
  (SOAP notes), diagnosis (ICD-10 picker), prescription, laboratory,
  radiology
- `components/scheduling` — FullCalendar appointment calendar + status badge
- `components/{documents,printing,communication,inventory,finance,
  authentication,authorization,accessibility,utilities}`
- `hooks/` — use-permissions, use-debounce, use-pagination, use-data-table,
  use-notifications (sonner), use-media-query, use-network-status
- `providers/` — theme, auth (Inertia-shared props), notification, query
- `lib/` — utils(cn), constants, formatters, validators (zod), permissions,
  api-client, url
- `types/` — JSDoc typedefs | `styles/` — tokens.css, themes.css, globals.css

## Conventions

- Pages: `resources/js/Pages/**/*.jsx`, rendered via `Inertia::render()`
- Shared props (Inertia): `auth.user`, `tenant.company`, `tenant.branch`,
  `settings`, `flash` — see `HandleInertiaRequests`
- Default seed: company `HQ`/Main Clinic, branch `MAIN`, user
  `hamisimzamo309@gmail.com` / `12345678`
- `/` redirects to `/login`; auth pages share `AuthLayout`
  (split teal panel + icon ring). No public registration — users
  are created by admins
- Keep list filters via DataTable's built-in `globalFilter`; server-side
  search feeds the page component through props
- **Master pages**: new masters subclass `MasterController` (routes ride
  the slug loop in `routes/web.php`) + a 3-line `Pages/Masters/<Name>.jsx`
  re-export of `MasterPage`. Every `meta.fields` entry MUST declare
  `span: 'half'|'full'|'inline'` — the span chooses where the field lands
  in the dialog, and a field with no span never renders (silent drop).
  `display_order` is `NOT NULL DEFAULT 0` on every master table; the
  controller coalesces blank → 0 (fixed Dec 2026 — do not re-introduce
  an explicit null).
