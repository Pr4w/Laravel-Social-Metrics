# Laravel Social Metrics

Auth-agnostic social analytics engine: account-level and post-level engagement across Instagram (through a Facebook Page or with Instagram Login), Facebook, TikTok, YouTube, LinkedIn, Threads, X (Twitter), Bluesky and Pinterest.

It depends on no auth provider. You hand it an access token (inline, or via a resolver you control) and it fetches, normalizes and aggregates metrics. It pairs naturally with `pr4w/laravel-social-tokens`, but that is one option, not a requirement: any token source works.

Return-value-primary: every call gives you a `MetricsResult` synchronously. Events fire in addition, never instead.

## Install

```bash
composer require pr4w/laravel-social-metrics
php artisan vendor:publish --tag=social-metrics-config
```

The published config holds only app-level settings — API versions, a couple of tuning
knobs, and the events switch. It carries **no credentials and no account identifiers**:
tokens, the YouTube API key, and account ids are all passed per call (see
[How identifiers work](#how-identifiers-work-accountid-first-meta-for-the-rest)). There
are no required env vars.

YouTube specifically takes either an OAuth `accessToken` (which resolves the channel
via `channels.list?mine=true` — no key or channel id needed) or an API key passed as
`meta['api_key']`. See the YouTube note under
[Notes / verify before production](#notes--verify-before-production).

## Quick start (single account, you hold the token)

Simplest possible: call a driver directly with a token.

```php
use Pr4w\SocialMetrics\Facades\SocialMetrics;
use Pr4w\SocialMetrics\Support\MetricsContext;

$result = SocialMetrics::driver('instagram')->fetchPostMetrics(
    ['17841400000000001', '17841400000000002'],
    new MetricsContext('instagram', accessToken: $token),
);
```

Or use the orchestrator with the token inline on each ref:

```php
use Pr4w\SocialMetrics\Support\PostRef;

$result = SocialMetrics::fetchPosts([
    PostRef::make('instagram', '178414...', accountId: 'main', accessToken: $token),
]);
```

`nativeId` is the platform id the insights endpoint accepts (media id, video id,
LinkedIn URN). `accountId` is your own label, used to group refs and echoed back
in results and events — for **post** metrics it is whatever you want: a primary key,
a handle, anything. For **account** metrics there is no separate `nativeId`, so
`accountId` doubles as the platform-native account id (see
[How identifiers work](#how-identifiers-work-accountid-first-meta-for-the-rest)).

## Providing tokens: inline or a resolver

Every ref needs an access token (except YouTube's key-based path). You supply it
one of two ways — pick one, they don't mix per ref:

- **Inline** — set `accessToken` on the ref. Fine for one or a handful of accounts.
- **Resolver** — register a single callback that turns a `(platform, accountId)` pair
  into a token. Best when you loop over many accounts: refs stay lean and auth lives
  in one place.

The resolver contract is small: given the platform and *your* `accountId`, return a
token. That's it.

```php
use Pr4w\SocialMetrics\Support\ResolvedAccount;

// Register once, e.g. in a service provider:
SocialMetrics::resolveAccountsUsing(function (string $platform, string|int|null $accountId) {
    $token = MyTokenStore::tokenFor($platform, $accountId);   // your own store

    return $token
        ? new ResolvedAccount($token)
        : null;   // no token -> this account is flagged needs_reconnect; the run continues
});

// Refs now carry no token — just platform, native id, and your accountId:
$result = SocialMetrics::fetchPosts([
    PostRef::make('instagram', '178414...', accountId: 1),
    PostRef::make('instagram', '178402...', accountId: 7),   // different account, its own token
    PostRef::make('instagram_login', '180000...', accountId: 9),  // Instagram Login token (IGAA...)
    PostRef::make('youtube', 'dQw4w9WgXcQ', meta: ['api_key' => $ytKey]),  // key-based, no token
    PostRef::make('linkedin', 'urn:li:share:7123...', accountId: 3),
    PostRef::make('linkedin', 'urn:li:share:7124...', accountId: 3, meta: ['organization_urn' => 'urn:li:organization:123']),  // a page's post
]);
```

`accountId` is whatever key your store uses (a DB id, a handle) — the resolver receives
it and looks up the matching token. Returning `null` (or a `ResolvedAccount` with no
token) marks just that account `needs_reconnect` and moves on; one dead token never
sinks the batch.

Two extras, both optional:
- Pass a resolver for a single call instead of globally: `SocialMetrics::fetchPosts($refs, $resolver)`.
- If your `accountId` is a DB key rather than the platform-native id, return the native
  id in the resolver's `meta` (see [How identifiers work](#how-identifiers-work-accountid-first-meta-for-the-rest)).
  Otherwise `meta` is unnecessary. When the resolver supplies the token, a non-empty
  `meta` from it replaces the ref's, except for whose LinkedIn post it is: a post ref's
  own `organization_urn` or `is_person` is kept.

In practice you map stored publications straight into refs:

```php
$refs = $publications->map(fn ($p) => PostRef::make($p->platform, $p->native_id, $p->account_id));
$result = SocialMetrics::fetchPosts($refs);
```

### Example resolver: pr4w/laravel-social-tokens

The package never references social-tokens. If you use it, the resolver is a few lines:

```php
use Pr4w\SocialMetrics\Support\ResolvedAccount;
use Pr4w\SocialTokens\SocialTokens;
use Pr4w\SocialTokens\Models\SocialAccount;
use Pr4w\SocialTokens\Exceptions\NeedsReconnectException;

SocialMetrics::resolveAccountsUsing(function (string $platform, string|int|null $accountId) {
    $account = $accountId
        ? SocialAccount::whereKey($accountId)->first()
        : SocialAccount::where('provider', $platform)->first();

    if (! $account) {
        return null;
    }

    try {
        $token = app(SocialTokens::class)->validAccessTokenFor($account);   // refreshes transparently
    } catch (NeedsReconnectException) {
        return null;   // flagged needs_reconnect, run continues
    }

    // If your accountId already IS the platform-native id (IG user id, channel id,
    // LinkedIn URN, ...), just return the token — nothing else is needed:
    return new ResolvedAccount($token);

    // --- or, if accountId is a DB key, alias the real native id per platform ---
    // (only include the keys for platforms this account actually uses):
    // return new ResolvedAccount($token, meta: [
    //     'ig_user_id'       => data_get($account->profile, 'ig_user_id'),
    //     'threads_user_id'  => data_get($account->profile, 'threads_user_id'),
    //     'channel_id'       => data_get($account->profile, 'channel_id'),
    //     'organization_urn' => data_get($account->profile, 'organization_urn'), // urn:li:organization:...
    // ]);
});
```

## Reading the result

```php
$result->successful();                      // bool
$result->posts;                             // Collection<PostMetrics>
$result->errors;                            // Collection<MetricsError>

$m = $result->postFor('instagram', '178414...');
$m->views; $m->likes; $m->comments; $m->shares; $m->saves; $m->reach; $m->raw;
```

`null` on a metric means the platform does not expose it (or hid it). `0` is a real
zero. Do not coalesce one into the other.

## Account metrics

There is no implicit "all accounts": this package owns no account store, so you
enumerate the accounts you care about and hand in `AccountRef`s. Supply the token
inline, or rely on the resolver.

```php
use Pr4w\SocialMetrics\Support\AccountRef;

// Pass the platform-native id as accountId — no meta needed
$result = SocialMetrics::fetchAccounts([
    AccountRef::make('instagram', accountId: '17841400000000001', accessToken: $igToken),
    AccountRef::make('instagram_login', accountId: '17841400000000099', accessToken: $igaaToken),
    AccountRef::make('youtube',   accountId: 'UC...', meta: ['api_key' => $key]),       // key path
    AccountRef::make('youtube',   accessToken: $ytToken),                               // OAuth: mine=true, no id
    AccountRef::make('linkedin',  accountId: 'urn:li:person:abc123', accessToken: $liToken),
    AccountRef::make('linkedin',  accountId: 'urn:li:organization:123', accessToken: $liToken),
]);

// meta only when your accountId is a DB key (alias the real id), or rely on the resolver
$result = SocialMetrics::fetchAccounts([
    AccountRef::make('tiktok', accountId: 7),                                           // resolver maps 7 -> token
    AccountRef::make('instagram', accountId: 7, meta: ['ig_user_id' => '17841400000000001']),
]);

$result->accounts;                          // Collection<AccountMetrics>
$a = $result->accountFor('tiktok', $openId);
$a->followers; $a->following; $a->posts; $a->views;
```

### How identifiers work: `accountId` first, `meta` for the rest

Every driver is handed the same three things: the platform, one **native id**, and a
**token**. `accountId` is that native id — you rarely need `meta` at all.

- **Post metrics.** The post's `nativeId` carries the id; `accountId` is only a label
  (it groups refs and selects the token). It can be anything. One exception: a LinkedIn
  page's posts are read through the page, so its URN has to be the `accountId`, or
  `meta['organization_urn']` when the `accountId` is your own label.
- **Account metrics.** There is no separate id, so the driver uses `accountId` itself
  as the platform-native account id (IG user id, YouTube channel id, LinkedIn URN, …).
  Pass the real native id as `accountId` and you need nothing else.

`meta` is the escape hatch for what does not fit that shape:

1. **A second signal that isn't an id.** Some drivers need more than an id — e.g.
   facebook `facebook_content` to force `post`/`reel` classification. (LinkedIn's
   `is_person` used to live here; the URN now implies it — see the LinkedIn note.)
2. **An id override / alias.** If your `accountId` is a DB key rather than the platform
   id, supply the real id under the platform's alias key; it wins over `accountId`.
   This is what lets `accountId: 1` coexist with the real native id.

Resolution order for the account id is `meta['<alias>'] ?? accountId`. Account
identifiers are never read from the package config — you supply them per call.

| Platform  | id alias key         | extra meta         | notes |
|-----------|----------------------|--------------------|-------|
| instagram | `ig_user_id`         | —                  | account metrics only |
| instagram_login | `ig_user_id`   | —                  | account metrics only; the professional account's id (`/me` `user_id`) |
| facebook  | `page_id`            | `facebook_content` | Post nativeId is the `{pageId}_{postId}` composite (feed posts and reels); a bare id is a video id. Composite ids are routed by their attachment; force it with `facebook_content` = `post`/`reel` |
| threads   | `threads_user_id`    | —                  | account metrics only |
| youtube   | `channel_id`         | `api_key`          | auth is chosen by field: `accessToken` → OAuth (`mine=true`, no id needed); otherwise `meta['api_key']` + a `channel_id` |
| linkedin  | (pass the URN as `accountId`) | `is_person`, `organization_urn` | type is read from the URN, for posts too: a page's posts need its URN; see LinkedIn note below |
| tiktok    | —                    | —                  | open_id comes back from the API |
| twitter   | —                    | —                  | post metrics only; nativeId is the post id |
| bluesky   | `did`                | —                  | no token; nativeId is the post's AT URI in its DID form; the account is a DID or a handle |
| pinterest | `board_id`           | `api_url`          | nativeId is the Pin id; the account is a board (accountId its id) |

**Bottom line:** pass the native id as `accountId` and skip `meta` entirely — reach for
`meta` only when a driver needs a second signal, or when your `accountId` isn't the
native id.

## Events

Toggle with `social-metrics.events`. Each carries the relevant DTO and your `accountId`.

- `PostMetricsFetched`
- `AccountMetricsFetched`
- `MetricsFetchFailed`
- `MetricsRunCompleted` (once per run, carries the full `MetricsResult`)

## Errors

Errors are data, not exceptions. Drivers never throw for partial failures: a dead
post becomes a `MetricsError` in `$result->errors` and the run continues, so one
deleted id never sinks the other 49 in a batch. (If you want exception control flow
in a single-item job, derive it: `if (! $error->retryable()) throw new MyException($error->message);`.)

Each `MetricsError` carries a fine-grained `reason` (`ErrorReason`) for logging and a
coarse `category()` (`ErrorCategory`) for decisions:

| category    | meaning                                            | retryable |
|-------------|----------------------------------------------------|-----------|
| `temporary` | throttling, transport blip, server 5xx             | yes       |
| `permanent` | deleted/unsupported object, bad config, missing scope | no     |
| `reconnect` | token revoked or expired, account needs re-auth    | no        |
| `unknown`   | the driver could not classify it, review and map   | no        |

The `permission` reason (category `permanent`) means the token is valid but was never
granted a scope the endpoint needs, e.g. LinkedIn's 403 `ACCESS_DENIED`. Reconnecting
with the same scopes will not fix it, which is why it is not `reconnect`.

Use `retryable()` (true only for `temporary`) rather than hardcoding reasons:

```php
if ($error = $result->errors->first()) {
    if ($error->retryable()) {
        $this->release(120);
        return;
    }

    if ($error->category() === ErrorCategory::Reconnect) {
        // mark the account for re-auth
    }

    Log::warning('Metrics fetch error', [
        'reason' => $error->reason->value, 'category' => $error->category()->value, 'message' => $error->message,
    ]);
    return;
}
```

### Classification is per-platform

Each vendor shapes errors differently, so each driver classifies its own. The Meta
drivers (Instagram, Instagram Login, Facebook, Threads) share the `ClassifiesGraphErrors`
trait (Graph `code`/`error_subcode`: 190 is `needs_reconnect`; 4, 17, 32, 613 and the
80000-80014 business use case limits, such as 80002 for an Instagram account, are
`rate_limited`; a `#100` is `not_found` only for a missing object,
subcode 33 or "does not exist"; any other `#100`, such as a retired metric, is
`configuration`, so the post is not dropped; `#10` and the 200-299 API Permission range
are `permission`, even when the `#10` message says "Object does not exist", because a
live post read with the wrong token gets the same message); YouTube reads Google `error.errors[].reason`; TikTok
reads its string `error.code` (it returns HTTP 200 with an error body); LinkedIn maps a
403 (`ACCESS_DENIED`) to `permission` and otherwise uses the status-based default. The base `AbstractDriver::classifyError()` is the fallback
every driver defers to for codes it does not recognize, and it sends anything it
cannot place to `unknown`.

That `unknown` bucket is deliberate: an error the package has not been taught yet is
flagged (not silently treated as a generic HTTP error), so you can see it in logs and
add a mapping. Override `classifyError(int $status, array $body): ErrorReason` in your
own driver, or in a subclass registered via `extend()`, to teach it new codes.

## Custom drivers

```php
use Pr4w\SocialMetrics\Contracts\MetricsDriver;

SocialMetrics::extend('mastodon', fn () => new MastodonMetricsDriver());
```

Implement `MetricsDriver`, or extend `AbstractDriver` for the shared HTTP error
mapping, `int()` null-safe casting, and Graph insight flattening. A driver only ever
sees a `MetricsContext` (platform, token, accountId, meta, config); it never knows
where the token came from.

## Testing

```bash
composer install
composer test
```

The suite uses Pest and Orchestra Testbench, with `Http::fake()` standing in for the
platform APIs.

## Notes / verify before production

- **Account-level endpoints** (IG `followers_count`, Threads `threads_insights`,
  TikTok `user/info`, YouTube `channels.statistics`, Facebook page `followers_count`,
  LinkedIn) were written from the
  documented API shapes, not from battle-tested code like the post-level fetchers.
  Confirm field names and permissions against current docs.
- **LinkedIn post metrics** depend on whose posts they are. When the context names an
  organization (its URN as `accountId`, or `meta['organization_urn']` from the ref or the
  resolver), they are read as that page's posts; otherwise as the member's own. A
  `urn:li:person:…` as `accountId` always means the member. If your resolver returns an
  `organization_urn` for an account that also has personal posts, set
  `meta: ['is_person' => true]` on those refs: they would otherwise be read as the page's,
  and come back with null views, reach and shares.

  | posts | metric | source | scope |
  |-------|--------|--------|-------|
  | member | views (impressions), reach, shares, likes, comments, saves | `memberCreatorPostAnalytics` (`IMPRESSION`, `MEMBERS_REACHED`, `RESHARE`, `REACTION`, `COMMENT`, `POST_SAVE`) | `r_member_postAnalytics` |
  | member | likes, comments (fallback) | `socialActions` | `r_member_social`, which regular apps don't get |
  | page | views (impressions), reach, shares | `organizationalEntityShareStatistics` (`impressionCount`, `uniqueImpressionsCount`, `shareCount`) | `rw_organization_admin`, from an `ADMINISTRATOR` of the page |
  | page | likes, comments | `socialActions`, then `likeCount` and `commentCount` | `r_organization_social` |
  | page | proof of a zero | `posts` (`author`, `lifecycleState`), only for a post the statistics leave out | `r_organization_social` |

  **A member's posts.** The analytics endpoint only covers the authenticated member's own
  posts. Every metric comes from it and `socialActions` is only called when `REACTION` or
  `COMMENT` fails, for those posts only. That is also what happens to a page's post whose
  page is not named: it comes back with likes and comments (which take
  `r_organization_social` there), and null views, reach, shares and saves. `REACTION`
  counts every reaction type, like `likesSummary.totalLikes`.
  `POST_SAVE` needs `LinkedIn-Version` 202604 or later; on an older
  `drivers.linkedin.api_version`, saves stay null.

  **A page's posts.** One statistics request covers up to 10 posts of the page, plus one
  `socialActions` request per post, and one `posts` request per post the statistics leave
  out. Refs are grouped by account, then by the `organization_urn` and `is_person` they
  carry, so one account can hold several pages and the member's own posts.
  - The counts are organic only (sponsored activity is in LinkedIn's Ad Analytics).
    `clickCount` and `engagement` stay in `raw['shareStatistics']`; saves are null. Reach
    is null when LinkedIn leaves it out, unless the post has 0 impressions.
  - LinkedIn leaves a post out of the statistics, without an error, when it has no
    activity, but also when it was deleted or is not the page's. So the driver reads the
    post itself: views, reach and shares are 0 only when its author is the page, it is
    `PUBLISHED`, and `socialActions` shows no like or comment. A 404 is `not_found`.
    Anything else leaves them null: another author (`configuration`), a member's own post
    (LinkedIn answers 403, `permission`), a call that failed.
  - The statistics only cover a rolling 12 months. An older post (its id holds its
    creation date) is not asked for: views, reach and shares are null, never 0, and
    `raw['shareStatistics_error']` has the reason `unsupported`. Keep the last values you
    stored if you want to go on showing them.
  - A 403 on the statistics is `permission`: the token lacks `rw_organization_admin`, or
    its member is not an `ADMINISTRATOR` of the page. Likes and comments are kept. Don't
    rely on it to detect a page the member doesn't manage: LinkedIn can answer 200.
  - A count can fall below zero (an unlike of a sponsored like is taken off the organic
    count): it is read as 0, and raw keeps the number LinkedIn sent.

  Whenever views, reach and shares are null for a page's post,
  `raw['shareStatistics_error']` says why.

  A post is returned whenever any source produced a metric. A failed source leaves its
  fields null and is described in raw: `raw['analytics']` (null counts) for a member's
  post, `raw['shareStatistics_error']` for a page's, `raw['socialActions_error']` for both,
  the last two as `status`, `reason` and `message`. An error (and no `PostMetrics`) is
  reported only when nothing came back for that URN, preferring a retryable failure so a
  throttled call still retries (for a page's post, `not_found` comes first: a 404 there is
  always the post itself).
- **LinkedIn account metrics** read person vs entity straight from the URN you pass as `accountId`:
  `urn:li:person:…` uses `memberFollowersCount?q=me` (the token owner); any other typed
  entity (`urn:li:organization:…`, `urn:li:school:…`, brand) is treated as an
  organization and uses `networkSizes` on that URN. Only when you pass a non-`urn:li:`
  identifier does it fall back to `meta['is_person']`, then to whether an org URN
  resolves (from `meta['organization_urn']`). Note: `networkSizes` currently
  uses the `COMPANY_FOLLOWED_BY_MEMBER` edge, so follower counts for non-company
  entities (e.g. schools) may need a different edge — classification is correct, but
  verify that fetch.
- **YouTube** chooses auth per call by which credential the ref/resolver carries —
  no config flag. An `accessToken` uses OAuth (Bearer): account stats call
  `channels.list?part=statistics&mine=true` (channel from the token, no id or key
  needed). Otherwise the API key is used (sent as `?key=`), supplied per call as
  `meta['api_key']` — so callers holding several keys pass one per ref/account — plus
  an explicit `channel_id`. Account stats are
  lifetime totals only (`subscriberCount`, `viewCount`, `videoCount`); periodized
  analytics (watch time, subs gained/lost, per-day views) live in the separate
  **YouTube Analytics API** (`youtubeAnalytics.reports.query`, OAuth-only), not wired
  up yet.
- **Instagram Login** (platform `instagram_login`, the key of laravel-social-tokens'
  connector) is for professional accounts connected through "Instagram API with
  Instagram Login", with no Facebook Page. Their tokens (`IGAA…`) only work on
  `graph.instagram.com`, so this driver never calls `graph.facebook.com`, and the
  Graph Batch endpoint, which is not documented there, is not used: one
  `GET /{media-id}/insights` per media, fired in parallel, so a failed media only fails
  its own id. Same metrics and mapping as `instagram` (`views`, `reach`, `likes`,
  `comments`, `shares`, `saved` as saves; `total_interactions` in raw). Likes, comments
  and saved do not exist for stories, so a story id gets an error for that id
  (`configuration`), not a crash. Account: `GET /{ig-user-id}?fields=followers_count,
  follows_count,media_count`, with the id from `meta['ig_user_id'] ?? accountId`;
  `drivers.instagram_login.graph_version` sets the version. The `instagram` driver is
  unchanged and still uses `graph.facebook.com`.
- **Facebook** reads feed posts from `/{postId}/insights` (`post_media_view` as views,
  `post_total_media_view_unique` as reach, `post_reactions_by_type_total` summed into
  likes; the `post_impressions*` metrics were retired on June 15, 2026). Reels and videos
  are read from `/{videoId}/video_insights`, which only takes the video id
  (`blue_reels_play_count` as views, the reaction map summed into likes, reach null). A
  bare id is treated as a video id. A `{pageId}_{postId}` composite can be either: store
  reels that way, since Graph refuses the bare reel post id ("#12 singular statuses API
  is deprecated"). The driver reads the composite's first attachment, and a video
  attachment sends its target id to `video_insights` (kept in `raw['video_id']`; the
  result keeps your composite as `nativeId`). That lookup costs one extra batch call per
  50 composite ids; `facebook_content` = `post` skips it. If the lookup is throttled, hits
  a 5xx or needs a reconnect, that error is reported. Any other lookup error (Graph
  answers a deleted post with a vague `#10` there) is not: the id is read as a feed post
  and the `/insights` call decides, so a deleted post comes back as `not_found` (subcode
  33) and a real permission gap as `permission`. A post forced to `reel` has no such
  fallback and reports the lookup error. Comments and shares are
  not exposed as discrete counts on either endpoint, so they stay null; reels keep plays,
  replays, watch time and social_actions in raw.
- **X (Twitter)** (platform `twitter`) reads `GET /2/tweets?ids=…&tweet.fields=public_metrics`,
  100 ids per call, with the user's OAuth 2 token (`tweet.read`). `impression_count` is
  views, `like_count` likes, `reply_count` comments, `retweet_count + quote_count`
  shares, `bookmark_count` saves; reach is null and `public_metrics` is kept in raw.
  Every post read is billed (pay-per-use), so the driver deduplicates ids, requests each
  one at most once per call and never retries. An id missing from `data` is matched
  against `errors`: "Could not find" is `not_found`, a protected account's post is
  `permission`. A 401 is `needs_reconnect`, 429 `rate_limited`, 402 (out of credits)
  `configuration`; after a 401, 402 or 429 the remaining batches are not sent and their
  ids get the same error. Account metrics are not implemented for X.
- **Bluesky** (platform `bluesky`) reads the public AppView (`public.api.bsky.app`,
  `drivers.bluesky.appview` to point elsewhere), so it needs no token. Posts:
  `app.bsky.feed.getPosts`, 25 AT URIs per call; `likeCount` is likes, `replyCount`
  comments, `repostCount` shares, `bookmarkCount` saves, and `quoteCount` stays in raw.
  Bluesky exposes no views or reach (null). Store a post's URI in its DID form
  (`at://did:…/app.bsky.feed.post/…`, as `createRecord` returns it): a handle can
  change, so a handle-based URI, a web URL or a bare rkey is reported as
  `configuration` and never sent (one bad URI would otherwise fail its whole call).
  `getPosts` silently leaves out a deleted post, but also every post of a deactivated
  or taken down account, which can come back. For missing posts only, the driver reads
  each author's profile once: an active author means the post was deleted
  (`not_found`); a deactivated or taken down author gives `unknown`, so the post is
  logged without being dropped. Account: `app.bsky.actor.getProfile` (actor =
  `meta['did'] ?? accountId`, a DID or a handle) gives followers, following and posts;
  the result keeps the identifier you asked with as `accountId`, and the DID is in raw.
  A deactivated or taken down account is `unknown` there too.
- **Pinterest** (platform `pinterest`) reads `GET /pins/{id}/analytics` with the
  member's OAuth token (`boards:read`, `pins:read`), one call per Pin. Pinterest keeps
  90 days of daily metrics: `IMPRESSION` (views) and `SAVE` (saves) are summed over the
  last 90 days, a Pin's whole life until it is 90 days old, while `TOTAL_REACTIONS`
  (likes) and `TOTAL_COMMENTS` (comments) are lifetime totals. `PIN_CLICK` and
  `OUTBOUND_CLICK` stay in raw; shares and reach are null. A 403 (some analytics are
  business accounts only) is `permission`, a deleted Pin `not_found`; after a 401 or a
  429 the remaining Pins are not requested and get the same error. The account is a
  board (Pins are published to boards): `GET /boards/{id}` gives its followers and
  Pins. Pinterest's board counter can fall below zero once Pins leave the board; such
  a count is null (unknown), and raw keeps the number Pinterest sent. Pinterest's
  Sandbox has no analytics; `drivers.pinterest.api_url`, or
  `meta['api_url']` per call, points the driver at another host.
- **TikTok** cannot query by id, so it pages the account listing and filters. Raise
  `drivers.tiktok.max_videos` if you request ids older than the window.
