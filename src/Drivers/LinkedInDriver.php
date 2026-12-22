<?php

namespace Pr4w\SocialMetrics\Drivers;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Pr4w\SocialMetrics\Data\AccountMetrics;
use Pr4w\SocialMetrics\Data\DriverResult;
use Pr4w\SocialMetrics\Data\MetricsError;
use Pr4w\SocialMetrics\Data\PostMetrics;
use Pr4w\SocialMetrics\Enums\ErrorReason;
use Pr4w\SocialMetrics\Enums\MetricScope;
use Pr4w\SocialMetrics\Support\MetricsContext;

/**
 * LinkedIn posts. nativeId is the full URN (urn:li:share:... or
 * urn:li:ugcPost:...). The context decides how they are read: a page's posts when
 * it names an organization, a member's otherwise (see postsPage()).
 *
 * A member's posts come from two sources:
 *
 *   - memberCreatorPostAnalytics, the primary source, one query per queryType:
 *     IMPRESSION (views), MEMBERS_REACHED (reach), RESHARE (shares), REACTION
 *     (likes, all reaction types), COMMENT (comments), POST_SAVE (saves, needs
 *     LinkedIn-Version 202604 or later). Needs r_member_postAnalytics, and only
 *     covers the authenticated member's own posts.
 *   - socialActions, the fallback for likes and comments, asked only for posts
 *     whose REACTION or COMMENT query failed: in practice company page posts
 *     whose page the context does not name. Needs r_organization_social there (on
 *     a member's post it needs the closed r_member_social, so it is never asked
 *     first).
 *
 * A page's posts never go through memberCreatorPostAnalytics, which refuses them
 * (403 "Viewer is not same with the author"), but through:
 *
 *   - organizationalEntityShareStatistics, one query per lot of posts, for views,
 *     reach and shares. Needs rw_organization_admin and an ADMINISTRATOR of the
 *     page. It only covers a rolling 12 months.
 *   - socialActions, one query per post, for likes and comments.
 *   - posts, one query per post the statistics leave out. They do so for a post
 *     without activity, but also for a deleted one and for one that is not the
 *     page's, all without an error: only the page's own published post is a zero.
 *
 * A post is returned whenever any source produced a metric; failed sources are
 * left null and recorded in raw. An error is reported, with no PostMetrics, only
 * when nothing came back for that URN: a retryable one first, then a NotFound
 * from any source (the post is gone), then the one of the primary source
 * (memberCreatorPostAnalytics or the statistics); for a page's post, the NotFound
 * comes before the retryable one. The socialActions error comes
 * last: on a member's post it is always the r_member_social refusal ("member is
 * unauthorized"), which hides the real cause.
 *
 * Requests are fired in pools keyed by "{index}|{what}", then reassembled.
 */
class LinkedInDriver extends AbstractDriver
{
    /** memberCreatorPostAnalytics queryType => PostMetrics field. */
    private const ANALYTICS = [
        'IMPRESSION' => 'views',
        'MEMBERS_REACHED' => 'reach',
        'RESHARE' => 'shares',
        'REACTION' => 'likes',
        'COMMENT' => 'comments',
        'POST_SAVE' => 'saves',
    ];

    /**
     * Posts per organizationalEntityShareStatistics request. LinkedIn documents no
     * limit and no pagination there, but answers with "paging": {"count": 10}. A
     * post cut off by a page would read as a post without activity, so a lot
     * never holds more than that.
     */
    private const STATISTICS_LOT = 10;

    public function platform(): string
    {
        return 'linkedin';
    }

    private function headers(MetricsContext $context): array
    {
        return [
            'X-Restli-Protocol-Version' => '2.0.0',
            'LinkedIn-Version' => $context->config['api_version'] ?? '202605',
        ];
    }

    public function fetchPostMetrics(array $nativeIds, MetricsContext $context): DriverResult
    {
        $orgUrn = $this->postsPage($context);

        return $orgUrn === null
            ? $this->memberPosts($nativeIds, $context)
            : $this->organizationPosts($nativeIds, $orgUrn, $context);
    }

    /**
     * The page whose posts these are, null for a member's own. An accountId that is
     * a URN decides. Otherwise is_person wins over a page in meta: a member's
     * account can carry the page they manage next to their own posts. An
     * urn:li:member is a person too, under LinkedIn's older name.
     */
    private function postsPage(MetricsContext $context): ?string
    {
        $accountIsUrn = str_contains((string) $context->accountId, 'urn:li:');

        if ((! $accountIsUrn && ($context->meta['is_person'] ?? false)) || $this->isPerson($context)) {
            return null;
        }

        $urn = $this->orgUrn($context);

        return $urn === null || str_contains($urn, 'urn:li:member:') ? null : $urn;
    }

    private function memberPosts(array $nativeIds, MetricsContext $context): DriverResult
    {
        $result = new DriverResult;
        $token = $context->accessToken;
        $headers = $this->headers($context);

        $analytics = Http::pool(function (Pool $pool) use ($nativeIds, $token, $headers) {
            foreach ($nativeIds as $i => $urn) {
                foreach (array_keys(self::ANALYTICS) as $queryType) {
                    $pool->as("{$i}|{$queryType}")->withToken($token)->withHeaders($headers)
                        ->get($this->analyticsUrl($urn, $queryType));
                }
            }
        });

        // socialActions only carries likes and comments, so it is only worth
        // asking when one of those two analytics queries failed.
        $fallback = array_filter(
            $nativeIds,
            fn (string $urn, int|string $i) => ! $this->ok($analytics["{$i}|REACTION"] ?? null)
                || ! $this->ok($analytics["{$i}|COMMENT"] ?? null),
            ARRAY_FILTER_USE_BOTH,
        );

        $social = $fallback === [] ? [] : Http::pool(function (Pool $pool) use ($fallback, $token, $headers) {
            foreach ($fallback as $i => $urn) {
                $pool->as("{$i}|social")->withToken($token)->withHeaders($headers)
                    ->get($this->socialActionsUrl($urn));
            }
        });

        foreach ($nativeIds as $i => $urn) {
            $metrics = [];
            $raw = ['analytics' => []];
            $errors = [];

            foreach (self::ANALYTICS as $queryType => $field) {
                $slot = $analytics["{$i}|{$queryType}"] ?? null;
                $metrics[$field] = $raw['analytics'][$queryType] = $this->analyticsCount($slot);

                if ($metrics[$field] === null) {
                    $errors[] = $this->slotError($slot, MetricScope::Post, $urn, 'memberCreatorPostAnalytics');
                }
            }

            if (array_key_exists($i, $fallback)) {
                $slot = $social["{$i}|social"] ?? null;

                if ($this->ok($slot)) {
                    $metrics['likes'] ??= $this->toInt($slot->json('likesSummary.totalLikes'));
                    $metrics['comments'] ??= $this->toInt($slot->json('commentsSummary.aggregatedTotalComments'));
                    $raw['socialActions'] = $slot->json();
                } else {
                    // Listed after the analytics errors: it is only a likes/comments fallback.
                    $errors[] = $socialError = $this->slotError($slot, MetricScope::Post, $urn, 'socialActions');
                    $raw['socialActions_error'] = $this->partialError($socialError);
                }
            }

            $this->addOutcome($result, $urn, $metrics, $raw, $errors);
        }

        return $result;
    }

    private function organizationPosts(array $nativeIds, string $orgUrn, MetricsContext $context): DriverResult
    {
        $result = new DriverResult;
        $token = $context->accessToken;
        $headers = $this->headers($context);

        // What the statistics say of each URN: its counts, null when LinkedIn left
        // it out, or the reason there are none.
        $statistics = [];
        $asked = [];

        foreach (array_unique($nativeIds) as $urn) {
            if ($unsupported = $this->outsideStatistics($urn)) {
                $statistics[$urn] = $unsupported;
            } else {
                $asked[] = $urn;
            }
        }

        $lots = array_chunk($asked, self::STATISTICS_LOT);

        $responses = Http::pool(function (Pool $pool) use ($lots, $nativeIds, $orgUrn, $token, $headers) {
            foreach ($lots as $n => $lot) {
                $pool->as("{$n}|statistics")->withToken($token)->withHeaders($headers)
                    ->get($this->shareStatisticsUrl($orgUrn, $lot));
            }

            foreach ($nativeIds as $i => $urn) {
                $pool->as("{$i}|social")->withToken($token)->withHeaders($headers)
                    ->get($this->socialActionsUrl($urn));
            }
        });

        $unmatched = [];

        foreach ($lots as $n => $lot) {
            $slot = $responses["{$n}|statistics"] ?? null;
            $elements = $this->shareStatisticsElements($slot);
            $strangers = array_values(array_diff_key($elements ?? [], array_flip($lot)));

            foreach ($lot as $urn) {
                $statistics[$urn] = match (true) {
                    $elements === null => $this->slotError($slot, MetricScope::Post, $urn, 'organizationalEntityShareStatistics'),
                    isset($elements[$urn]) => ($elements[$urn]['totalShareStatistics'] ?? [])
                        ?: $this->statisticsError($urn, ErrorReason::Unknown, 'LinkedIn sent this post without its counts'),
                    // One of these may be the post under another URN: it isn't known to be missing
                    $strangers !== [] => $this->statisticsError($urn, ErrorReason::Unknown, 'LinkedIn answered for a post that was not asked for'),
                    default => null,
                };

                if ($strangers !== [] && ! isset($elements[$urn])) {
                    $unmatched[$urn] = $strangers;
                }
            }
        }

        $missing = array_keys($statistics, null, true);

        $posts = $missing === [] ? [] : Http::pool(function (Pool $pool) use ($missing, $token, $headers) {
            foreach ($missing as $urn) {
                $pool->as($urn)->withToken($token)->withHeaders($headers)
                    ->get('https://api.linkedin.com/rest/posts/' . urlencode($urn));
            }
        });

        foreach ($nativeIds as $i => $urn) {
            $slot = $responses["{$i}|social"] ?? null;
            $online = $this->ok($slot);
            $likes = $online ? $this->toInt($slot->json('likesSummary.totalLikes')) : null;
            $comments = $online ? $this->toInt($slot->json('commentsSummary.aggregatedTotalComments')) : null;
            $counts = $statistics[$urn];
            $raw = [];
            $errors = [];

            if ($counts === null) {
                $post = $posts[$urn] ?? null;
                $raw['shareStatistics'] = [];

                if ($this->ok($post)) {
                    $raw['posts'] = ['author' => $post->json('author'), 'lifecycleState' => $post->json('lifecycleState')];
                }

                $counts = $this->missingPostCounts($post, $urn, $orgUrn, $likes > 0 || $comments > 0);
            } elseif (is_array($counts)) {
                $raw['shareStatistics'] = $counts;
            }

            if ($counts instanceof MetricsError) {
                $raw['shareStatistics_error'] = $this->partialError($counts);
                $errors[] = $counts;
                $counts = [];
            }

            if (isset($unmatched[$urn])) {
                $raw['shareStatistics_unmatched'] = $unmatched[$urn];
            }

            if ($online) {
                $raw['socialActions'] = $slot->json();
            } else {
                $socialError = $this->slotError($slot, MetricScope::Post, $urn, 'socialActions');
                $raw['socialActions_error'] = $this->partialError($socialError);

                // A post the statistics can't cover was never asked there: what
                // is worth reporting is why socialActions failed.
                $errors = in_array($urn, $asked, true) ? [...$errors, $socialError] : [$socialError, ...$errors];
            }

            // Here a 404 is always the post itself, so it wins over a source that
            // could answer later: retrying would not bring the post back.
            $deleted = array_values(array_filter($errors, fn (MetricsError $e) => $e->reason === ErrorReason::NotFound));

            $views = $this->int($counts, 'impressionCount');

            $this->addOutcome($result, $urn, array_map($this->floor(...), [
                'views' => $views,
                // LinkedIn can leave the reach out: unknown, unless nobody saw the post
                'reach' => $this->int($counts, 'uniqueImpressionsCount') ?? ($views === 0 ? 0 : null),
                'shares' => $this->int($counts, 'shareCount'),
                'likes' => $likes ?? $this->int($counts, 'likeCount'),
                'comments' => $comments ?? $this->int($counts, 'commentCount'),
                'saves' => null,
            ]), $raw, $deleted ?: $errors);
        }

        return $result;
    }

    /**
     * A page's count, 0 when LinkedIn's is below zero: only organic likes are
     * counted, but an unlike of a sponsored one is taken off them. raw keeps the
     * number LinkedIn sent.
     */
    private function floor(?int $count): ?int
    {
        return $count === null ? null : max(0, $count);
    }

    /**
     * The counts of a post the statistics left out: zeros when it is proven to be
     * the page's own, published and without activity, otherwise why they are
     * unknown. A member's own post answers 403 here, a deleted one 404.
     */
    private function missingPostCounts(mixed $slot, string $urn, string $orgUrn, bool $active): array|MetricsError
    {
        if (! $this->ok($slot)) {
            return $this->slotError($slot, MetricScope::Post, $urn, 'posts');
        }

        $author = $slot->json('author');

        return match (true) {
            ! is_string($author) => $this->statisticsError($urn, ErrorReason::Unknown, 'LinkedIn left this post out, and does not say whose it is'),
            $author !== $orgUrn => $this->statisticsError($urn, ErrorReason::Configuration, "this post belongs to {$author}, not to {$orgUrn}"),
            $slot->json('lifecycleState') !== 'PUBLISHED' => $this->statisticsError($urn, ErrorReason::Unknown, 'LinkedIn left this post out, and it is not published'),
            $active => $this->statisticsError($urn, ErrorReason::Unknown, 'LinkedIn left this post out, though it has likes or comments'),
            default => ['impressionCount' => 0, 'uniqueImpressionsCount' => 0, 'shareCount' => 0],
        };
    }

    private function statisticsError(string $urn, ErrorReason $reason, string $message): MetricsError
    {
        return new MetricsError(
            'linkedin', MetricScope::Post, $urn, $reason, "organizationalEntityShareStatistics: {$message}.",
        );
    }

    /**
     * Add the post when any source produced a metric, an error otherwise: a
     * retryable failure first so the caller retries, then a NotFound so it stops
     * asking for a deleted post, then the first one listed.
     *
     * @param  array<string, ?int>  $metrics
     * @param  list<MetricsError>  $errors
     */
    private function addOutcome(DriverResult $result, string $urn, array $metrics, array $raw, array $errors): void
    {
        if ($errors !== [] && array_filter($metrics, fn (?int $value) => $value !== null) === []) {
            $errors = collect($errors);
            $result->addError(
                $errors->first(fn (MetricsError $e) => $e->retryable())
                    ?? $errors->first(fn (MetricsError $e) => $e->reason === ErrorReason::NotFound)
                    ?? $errors->first()
            );

            return;
        }

        $result->addPost(new PostMetrics(
            platform: 'linkedin',
            nativeId: $urn,
            views: $metrics['views'],   // impressions used as views
            likes: $metrics['likes'],
            comments: $metrics['comments'],
            shares: $metrics['shares'],
            saves: $metrics['saves'],
            reach: $metrics['reach'],
            raw: $raw,
            fetchedAt: now()->toImmutable(),
        ));
    }

    /** A failed source, as kept in the raw of a post another source answered for. */
    private function partialError(MetricsError $error): array
    {
        return [
            'status' => $error->httpStatus,
            'reason' => $error->reason->value,
            'message' => $error->message,
        ];
    }

    /**
     * Why the statistics can't cover a post, null when they can. Such a post is
     * never sent: they only hold a rolling 12 months, so nothing they say of an
     * older post is its total, and one URN of another type fails its whole lot
     * with a 400. The creation date is in the id: id >> 22 is a timestamp in ms.
     */
    private function outsideStatistics(string $urn): ?MetricsError
    {
        if (! preg_match('/^urn:li:(?:share|ugcPost):(\d+)$/', $urn, $match)) {
            return $this->statisticsError($urn, ErrorReason::Unsupported, 'only covers urn:li:share and urn:li:ugcPost posts');
        }

        return ((int) $match[1] >> 22) < now()->subMonthsNoOverflow(12)->getTimestampMs()
            ? $this->statisticsError($urn, ErrorReason::Unsupported, 'only covers the last 12 months, and this post is older')
            : null;
    }

    /**
     * Each type goes in its own list: a ugcPost in shares is a 400. Rest.li 2.0
     * lists keep their parentheses and commas, only the URNs are encoded.
     *
     * @param  list<string>  $urns
     */
    private function shareStatisticsUrl(string $orgUrn, array $urns): string
    {
        $url = 'https://api.linkedin.com/rest/organizationalEntityShareStatistics'
            . '?q=organizationalEntity&organizationalEntity=' . urlencode($orgUrn);

        foreach (['shares' => 'urn:li:share:', 'ugcPosts' => 'urn:li:ugcPost:'] as $parameter => $prefix) {
            $list = array_filter($urns, fn (string $urn) => str_starts_with($urn, $prefix));

            if ($list !== []) {
                $url .= "&{$parameter}=List(" . implode(',', array_map('urlencode', $list)) . ')';
            }
        }

        return $url;
    }

    /**
     * The elements of a lot by the URN each one names (their order is not the
     * request's), null when the call failed. LinkedIn leaves some posts out; when
     * no post of the lot exists it answers 400 instead, which says the same thing.
     *
     * @return array<string, array>|null
     */
    private function shareStatisticsElements(mixed $slot): ?array
    {
        if ($slot instanceof Response && $slot->status() === 400
            && str_contains($slot->body(), 'Unable to get activityIds')) {
            return [];
        }

        $elements = $this->ok($slot) ? $slot->json('elements') : null;

        return is_array($elements)
            ? collect($elements)->keyBy(fn (array $element) => $element['share'] ?? $element['ugcPost'] ?? '')->all()
            : null;
    }

    private function socialActionsUrl(string $urn): string
    {
        return 'https://api.linkedin.com/rest/socialActions/' . urlencode($urn);
    }

    private function analyticsUrl(string $urn, string $queryType): string
    {
        $type = str_contains($urn, 'ugcPost') ? 'ugc' : 'share';
        $encoded = urlencode($urn);

        return "https://api.linkedin.com/rest/memberCreatorPostAnalytics?q=entity&entity=({$type}:{$encoded})&queryType={$queryType}";
    }

    /** elements.0.count of an analytics slot: 0 when it has no rows, null when the call failed. */
    private function analyticsCount(mixed $slot): ?int
    {
        return $this->ok($slot) ? $this->toInt($slot->json('elements.0.count') ?? 0) : null;
    }

    private function ok(mixed $slot): bool
    {
        return $slot instanceof Response && $slot->successful();
    }

    /**
     * A missing scope comes back as 403 {"status":403,"code":"ACCESS_DENIED"}.
     * The token is valid, it was just never granted that permission, so this is
     * Permission (never retried) rather than NeedsReconnect. 401, 404, 429 and
     * 5xx keep the status-based default.
     */
    protected function classifyError(int $status, array $body): ErrorReason
    {
        if ($status === 403 || ($body['code'] ?? null) === 'ACCESS_DENIED') {
            return ErrorReason::Permission;
        }

        return parent::classifyError($status, $body);
    }

    /**
     * Account-level followers. Personal profiles use memberFollowersCount?q=me
     * (the token's own member, no identifier needed); organizations use
     * networkSizes on the org URN.
     *
     * Read straight from the supplied URN: only urn:li:person is a person, any
     * other typed entity (organization, school, brand) takes the networkSizes
     * path. If no typed urn:li: identifier is given, it falls back to
     * meta['is_person'], then to whether an entity URN resolves.
     */
    public function fetchAccountMetrics(MetricsContext $context): DriverResult
    {
        return $this->isPerson($context)
            ? $this->personFollowers($context)
            : $this->organizationFollowers($context);
    }

    private function personFollowers(MetricsContext $context): DriverResult
    {
        $result = new DriverResult;

        $response = Http::withToken($context->accessToken)
            ->withHeaders($this->headers($context))
            ->get('https://api.linkedin.com/rest/memberFollowersCount', ['q' => 'me']);

        if (! $response->successful()) {
            return $result->addError($this->httpError($response, MetricScope::Account));
        }

        return $result->setAccount(new AccountMetrics(
            platform: 'linkedin',
            accountId: (string) ($context->accountId ?? 'me'),
            followers: $response->json('elements.0.memberFollowersCount'),
            raw: $response->json() ?? [],
            fetchedAt: now()->toImmutable(),
        ));
    }

    private function organizationFollowers(MetricsContext $context): DriverResult
    {
        $result = new DriverResult;
        $orgUrn = $this->orgUrn($context);

        if (! $orgUrn) {
            return $result->addError(new MetricsError(
                'linkedin', MetricScope::Account, null, ErrorReason::Configuration,
                'Organization account has no URN. Pass the urn:li:organization:… as accountId, or meta[organization_urn] (via AccountRef or resolver).',
            ));
        }

        $response = Http::withToken($context->accessToken)
            ->withHeaders($this->headers($context))
            ->get('https://api.linkedin.com/rest/networkSizes/' . urlencode($orgUrn), [
                'edgeType' => 'COMPANY_FOLLOWED_BY_MEMBER',
            ]);

        if (! $response->successful()) {
            return $result->addError($this->httpError($response, MetricScope::Account));
        }

        return $result->setAccount(new AccountMetrics(
            platform: 'linkedin',
            accountId: (string) $orgUrn,
            followers: $response->json('firstDegreeSize'),
            raw: $response->json() ?? [],
            fetchedAt: now()->toImmutable(),
        ));
    }

    private function isPerson(MetricsContext $context): bool
    {
        // LinkedIn URNs are self-describing. Only urn:li:person is a person;
        // every other typed entity (organization, school, brand, ...) uses the
        // networkSizes path, so default to "not a person" once a URN is typed.
        foreach ($this->urnCandidates($context) as $urn) {
            if (str_contains($urn, 'urn:li:person')) {
                return true;
            }

            if (str_contains($urn, 'urn:li:')) {
                return false;
            }
        }

        // No typed urn:li: identifier: honour an explicit flag, else treat as a
        // person unless an org URN was supplied via meta.
        if (array_key_exists('is_person', $context->meta)) {
            return (bool) $context->meta['is_person'];
        }

        return $this->orgUrn($context) === null;
    }

    /**
     * The entity URN for networkSizes and the share statistics: any non-person
     * LinkedIn entity (organization, school, brand). Prefers an explicit config/meta org URN,
     * then any typed non-person URN passed as an identifier.
     */
    private function orgUrn(MetricsContext $context): ?string
    {
        $candidate = $context->meta['organization_urn'] ?? null;

        if (! $candidate) {
            foreach ($this->urnCandidates($context) as $urn) {
                if (str_contains($urn, 'urn:li:') && ! str_contains($urn, 'urn:li:person')) {
                    $candidate = $urn;
                    break;
                }
            }
        }

        return $candidate ? (string) $candidate : null;
    }

    /**
     * @return list<string>
     */
    private function urnCandidates(MetricsContext $context): array
    {
        $candidates = [
            $context->accountId,
            $context->meta['urn'] ?? null,
            $context->meta['organization_urn'] ?? null,
        ];

        return array_values(array_filter($candidates, 'is_string'));
    }
}
