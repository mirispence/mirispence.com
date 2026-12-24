# CONTEXT.md

Domain and architectural reference for mirispence.com. Read this before exploring the codebase for any non-trivial task — see `docs/agents/domain.md` for how agent skills consume it. High-level stack/commands live in `.claude/CLAUDE.md`; this file goes deeper on layout, domains, and operational detail.

---

## What This Is

mirispence.com — personal artist/writer portfolio site with a full admin CMS.
**Not** a SaaS, marketplace, or multi-tenant app. No public registration, no e-commerce/payments.

---

## Repository Layout

```
app/
  Console/Commands/     # CreateUser, GenerateSitemap, Media/Backfill
  Http/
    Controllers/
      Admin/            # Full CRUD for all content types
      Public/           # Read-only public-facing controllers
      Settings/         # Profile, password, 2FA
    Requests/Admin/     # Form Request validation classes
  Jobs/                 # RegenerateArtworkImages (queued)
  Models/               # Artwork, Gallery, Book, Chapter, Tag, FeaturedItem,
                        #   ContactMessage, CommissionRequest, User
  Providers/            # AppServiceProvider (Gate defs, feature flags), FortifyServiceProvider,
                        #   HorizonServiceProvider
  Mail/                 # SubmissionReceived (queued owner email, plain text)
  Services/             # MarkdownRenderer, SubmissionNotifier
  Support/              # MatureConsent (session consent for nsfw_flag artwork, ADR-0004)
    Media/              # MediaUrlBuilder (single source of media URL sets)
    MediaLibrary/       # CustomPathGenerator
    Seo/                # SeoBuilder, SeoPayload
  Traits/               # HasUniqueSlug

resources/js/
  pages/                # Vue page components (Inertia pages)
  Layouts/              # PublicLayout, AdminLayout, AppLayout, AuthLayout, settings/Layout
  components/           # Shared Vue components (ui/*, ArtCard, etc.)
  actions/              # Auto-generated Wayfinder TypeScript actions (do not edit manually)
  composables/          # Vue composables
  app.ts                # Public + auth entry point
  admin.ts              # Admin panel entry point
  ssr.ts                # SSR entry point

routes/
  web.php               # Public routes + admin routes (role:admin guarded)
  settings.php          # /settings/* (auth guarded)
  console.php           # Scheduled commands
  ai.php                # MCP route (currently commented out)

database/
  migrations/           # All schema migrations
  factories/            # One factory per model
  seeders/              # DatabaseSeeder, RolesAndPermissionsSeeder

tests/
  Feature/
    Admin/              # CRUD tests for all admin resources
    Auth/                # Full Fortify auth flow tests
    Settings/            # Profile, password, 2FA settings tests
    PublicSiteTest.php   # All public routes, gallery/book covers, withPublicCover query count
    PublicUrlStructureTest.php # ADR-0005 URLs; old URLs 404; tag filter; published galleries on detail; sitemap
    PublicOriginalMediaLeakTest.php # No `original` key / original URL in public props or seo
    MatureContentGateTest.php # Flagged artwork: no URLs before consent, consent endpoint, SEO/hero exclusion
    ArtworkMediaUrlsTest.php # Artwork media_urls/thumb_url never expose the original
    SecurityFixesTest.php # XSS, admin gate, media permission, presigned original URL tests
    AdminLandingTest.php # Post-auth landing is /admin; /dashboard gone; non-admins 403
  Pest.php               # assertNoOriginalMedia() / assertNoMediaUrlsFor() recursive leak helpers
  Unit/
    SeoBuilderTest.php
    MediaUrlBuilderTest.php
    MarkdownRendererTest.php # Raw HTML / on* handlers stripped, unsafe link schemes neutralised

config/
  filesystems.php       # Defines r2_private, r2_public, media_private disks
  fortify.php            # Auth feature toggles
  horizon.php             # Queue config
  media-library.php       # Spatie Media Library config
  permission.php          # Spatie Permission config
```

---

## Domains

| Domain         | Models              | Routes                            | Admin CRUD              |
| -------------- | -------------------- | ---------------------------------- | ------------------------ |
| Artwork        | `Artwork`            | `/artwork` (`?tag=`), `/artwork/{slug}` | ✓                   |
| Gallery        | `Gallery`             | `/art`, `/art/{slug}`              | ✓                        |
| Book/Chapter   | `Book`, `Chapter`     | `/books`, `/books/{slug}` (`books` flag) | ✓ (`books` flag)   |
| Tag            | `Tag`                 | —                                  | ✓                        |
| Featured Items | `FeaturedItem`        | —                                  | ✓                        |
| Contact        | `ContactMessage`      | `/contact`                         | read/update/delete only  |
| Commission     | `CommissionRequest`   | **none**                           | read-only in Messages    |
| User           | `User`                | `/settings/*`                      | ✓                        |

Public art routes (ADR-0005; no redirects from the old `/art/{artwork}` and `/galleries/*` URLs, which now 404):

| URL | Route name | Controller | Page |
| --- | --- | --- | --- |
| `/art` | `art.index` | `Public\GalleryController@index` | `Public/Galleries/Index` (Gallery list on `?page=`, links to `/artwork`; below it "More artwork": published Artwork in no published Gallery, newest first, on `?artworks_page=`, hidden when empty) |
| `/art/{gallery:slug}` | `art.gallery` | `Public\GalleryController@show` | `Public/Galleries/Show` (back link to `/art`) |
| `/artwork` | `artwork.index` | `Public\ArtworkController@index` | `Public/Artwork/Index` (every published Artwork; `?tag=` only, an unknown tag gives an empty list; props `filters`, `activeTag`) |
| `/artwork/{artwork:slug}` | `artwork.show` | `Public\ArtworkController@show` | `Public/Artwork/Show` (canonical Artwork page; `artwork.galleries` lists only published Galleries; tag chips link to `/artwork?tag=`) |

The sitemap (`sitemap:generate`), canonical URLs and the Artwork JSON-LD `url` use these route names. Frontend links use the Wayfinder actions for `Public\ArtworkController` and `Public\GalleryController`.

---

## Key Models & Relationships

```
Artwork --< ArtworkGallery >-- Gallery   (pivot: sort_order)
Gallery >-- Artwork                      (cover_artwork_id, nullable, nullOnDelete: explicit cover)
Artwork --< ArtworkTag >-- Tag
Book --< Chapter
Book >-- Gallery                         (gallery_id, nullable, nullOnDelete: cover source)
FeaturedItem (morph: artwork | book)
ContactMessage --< CommissionRequest    (commission is a sub-record of contact; read-only in admin Messages)
User (has roles/permissions via Spatie)
```

Artwork appends (computed attributes on every load): `media_urls`, `thumb_url`, `image_status_label`, `publish_status_label`, `description_html`

Media URL sets (`media_urls`, `thumb_url`, `PublicArtworkResource`) are built only by `App\Support\Media\MediaUrlBuilder` (`public()` / `admin()`), which never exposes an `original` key. The raw `media` relation is hidden from Artwork serialization (Spatie's `Media::toArray()` includes `original_url`). Originals are reachable only via the gated `admin.media.original` route.

Mature content (ADR-0004): an Artwork with `nsfw_flag` gets **no media URLs** on public pages until the session consents. `App\Support\MatureConsent` keeps the consent in the Laravel session (revealed Artwork IDs + a "show all" flag, normal session lifetime) and is checked by `PublicArtworkResource` (emits `media_withheld: true` and `media_urls: []`) and `Gallery::cover_urls` (empty for a withheld cover, which also blanks the Book cover built from it). `POST /mature-consent` (`mature-consent.store`, `throttle:30,1`, CSRF via the web group) takes `artwork_id` or `all=1`; IDs that are missing, unpublished or unflagged are ignored. The Vue side (`NsfwGate.vue` + `useMatureConsent.ts`) posts consent and partially reloads the affected props; there is no client-side preference. Flagged artwork never feeds SEO images (`SeoBuilder` falls back, regardless of consent; the site fallback image skips flagged artwork) or the home hero (the single `heroArtwork` prop is the newest unflagged featured artwork, and is excluded from the `featuredArtworks` grid, which uses the gated card). The `Artwork::mature()` / `notMature()` scopes express the rule in queries. Any new public serialization of Artwork must go through `PublicArtworkResource` or apply `MatureConsent`. The `ArtworkFactory` default is `nsfw_flag = false`; use `->mature()` for flagged artwork.

Gallery has no media of its own (not `HasMedia`). Its cover is an explicit pick of one of its own member Artworks (`Gallery::coverArtwork()`, column `cover_artwork_id`), independent of the pivot `sort_order`. `cover_urls` (= cover Artwork's `MediaUrlBuilder::public()`, `[]` if no cover, the cover isn't published, or it is no longer a member) is not auto-appended: query with the `withPublicCover()` scope (eager-loads the cover chain + membership flag and appends it). The cover is chosen on gallery edit (validated as a member); create cannot set one because a new gallery has no members. `Artwork::syncGalleries()` clears the cover of any gallery the artwork leaves. See ADR-0003.

Book has no media of its own either (not `HasMedia`). It points at a Gallery (`Book::gallery()`, column `gallery_id`, picked from all galleries on admin create/edit), and its cover is that Gallery's cover Artwork. The `gallery` relation is hidden. The `cover` accessor (not auto-appended) returns `{urls: <gallery cover_urls>, gallery: {name, slug}}`, or `null` when there's no gallery, the gallery isn't published, or the gallery has no visible cover. Use the `withPublicCover()` scope (or `$book->loadPublicCover()` for one model). The public Book show hero renders `cover.urls.display` and links to `art.gallery`. With no cover, no hero is rendered. Admin books index rows carry `cover_thumb_url`.

---

## Feature flags

ADR-0006: Laravel Pennant with the `array` store. Every flag resolves from `config/features.php` and is global (the default scope is `null`).

| Flag | Env | Default | Off means |
| --- | --- | --- | --- |
| `books` | `FEATURE_BOOKS` | `false` | Public `books.*` and admin `admin.books.*` / `admin.chapters.*` routes return 404. Books is hidden from the public nav (desktop and mobile Sheet) and the admin nav. Home `featuredBooks` is `[]`, and the hero's first line and the home meta description drop "books". The sitemap leaves out `/books` and book URLs. Featured-item create/edit get no `books` list and no "Book" type option, and validation rejects `item_type=book`. Admin Tags skip the book count. Models, tables, data and the morph map are untouched. |

With `books` on and zero published books, `/books` shows an empty state instead of the grid.

To add a flag:
1. Add it to `config/features.php` and `.env.example`.
2. Define it in `AppServiceProvider::defineFeatures()`.
3. Add it to `features` in `HandleInertiaRequests::share()` and to the `Features` type in `resources/js/types/index.d.ts`.
4. Gate routes with `EnsureFeaturesAreActive::using('<flag>')`, which returns 404 when the flag is off. Gate PHP with `Feature::active('<flag>')` and Vue with `useFeatures()`.
5. Keep routes registered, because Wayfinder needs them.

In tests, `phpunit.xml` turns `books` on. To test it off, call `config(['features.books' => false])` and then `Feature::flushCache()`.

---

## Queue / Jobs

- `RegenerateArtworkImages` — tracks `image_status` on artwork (pending → processing → ready/failed)
- `SubmissionReceived` — owner email for each contact or commission submission, sent to `MAIL_OWNER_ADDRESS` with Reply-To set to the requester. `SubmissionNotifier` queues it after the record is saved, skips it when the address is unset, and reports rather than throws if queueing fails
- Dev: `QUEUE_CONNECTION=database` (run `php artisan queue:listen`)
- Prod: Redis + Horizon (`supervisorctl restart horizon` on deploy)

---

## Scheduler

- `sitemap:generate` runs daily (registered in `bootstrap/app.php` via `->withSchedule(...)`)

---

## CI / Deploy

- `ci.yml`: on PRs to `main` and pushes to `main`, runs `composer test`, `composer analyse` (PHPStan), `npx eslint .`, `npm run type-check`, `npm run format:check` (Prettier; generated Wayfinder dirs are in `.prettierignore`)
- `deploy.yml`: manual only (`gh workflow run deploy.yml -f action=deploy`, or Run workflow in GitHub Actions); merging to `main` does not deploy. It deploys the head of the deploy branch, and only if CI succeeded on that commit
- Deploy script: clone → composer install → npm ci + build → migrate → cache → reload fpm + horizon
- Mail: production setup is a manual server step, see `docs/mail-setup.md`
- Rollback (`-f action=rollback`): re-symlinks previous timestamped release; no CI check, and migrations are not reversed

---

## Known issues

See `.claude/CLAUDE.md` § Known incomplete areas for the current list — kept in one place to avoid drift between docs.
