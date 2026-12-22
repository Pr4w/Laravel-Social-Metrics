<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Pr4w\SocialMetrics\Data\MetricsResult;
use Pr4w\SocialMetrics\Enums\ErrorReason;
use Pr4w\SocialMetrics\Facades\SocialMetrics;
use Pr4w\SocialMetrics\Support\PostRef;
use Pr4w\SocialMetrics\Support\ResolvedAccount;

const ORGANIZATION = 'urn:li:organization:2414183';

const SHARE_STATISTICS = [
    'uniqueImpressionsCount' => 410,
    'shareCount' => 2,
    'engagement' => 0.05,
    'clickCount' => 11,
    'likeCount' => 15,
    'impressionCount' => 753,
    'commentCount' => 4,
];

const REFUSED = [403, ['status' => 403, 'code' => 'ACCESS_DENIED', 'message' => 'Not enough permissions to access']];
const GONE = [404, ['status' => 404, 'message' => 'Not Found']];

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-12-22 12:00:00', 'UTC')));

/** A post URN whose id carries its creation date, as LinkedIn's do. */
function pagePost(string $type, string $createdAt = '2026-12-01', int $n = 1): string
{
    return "urn:li:{$type}:" . ((CarbonImmutable::parse($createdAt, 'UTC')->getTimestampMs() << 22) | $n);
}

/** What socialActions answers for a post that is online. */
function online(int $likes = 0, int $comments = 0): array
{
    return [200, [
        'likesSummary' => ['totalLikes' => $likes],
        'commentsSummary' => ['aggregatedTotalComments' => $comments],
    ]];
}

/** What /rest/posts answers for a post the token can read. */
function authored(string $author = ORGANIZATION, string $state = 'PUBLISHED'): array
{
    return [200, ['author' => $author, 'lifecycleState' => $state, 'commentary' => 'Hello']];
}

/**
 * Fake a page's posts the way LinkedIn answers for them (checked on the real API
 * on 2026-12-22): a post without activity, deleted, or of another author is left
 * out of elements, which don't follow the order of the request; a lot in which no
 * post exists is a 400, and so is a ugcPost in shares.
 *
 * @param  array<string, array{social: array, statistics?: array, post?: array}>  $posts  post: the /rest/posts answer, by default the page's own published post, or a 404 when social is one
 * @param  ?array  $statistics  a [status, body] that answers every statistics request instead
 */
function fakePage(array $posts, ?array $statistics = null): void
{
    Http::fake(function (Request $request) use ($posts, $statistics) {
        $url = $request->url();

        if (str_contains($url, '/rest/socialActions/')) {
            [$status, $body] = $posts[urldecode(basename($url))]['social'] ?? GONE;

            return Http::response($body, $status);
        }

        if (str_contains($url, '/rest/posts/')) {
            $post = $posts[urldecode(basename($url))] ?? ['social' => GONE];
            [$status, $body] = $post['post'] ?? ($post['social'] === GONE ? GONE : authored());

            return Http::response($body, $status);
        }

        if (! str_contains($url, '/rest/organizationalEntityShareStatistics?')) {
            return Http::response(['message' => 'Viewer is not same with the author'], 403);
        }

        if ($statistics) {
            return Http::response($statistics[1], $statistics[0]);
        }

        $lists = askedLists($url);

        foreach (['shares' => 'share', 'ugcPosts' => 'ugcPost'] as $parameter => $type) {
            foreach ($lists[$parameter] as $urn) {
                if (! str_starts_with($urn, "urn:li:{$type}:")) {
                    return Http::response(['status' => 400, 'message' => "Invalid {$parameter}"], 400);
                }
            }
        }

        $asked = collect($lists)->flatten();

        if ($asked->every(fn (string $urn) => ($posts[$urn]['social'] ?? GONE)[0] === 404)) {
            return Http::response(['status' => 400, 'message' => 'Unable to get activityIds from any of the given shares'], 400);
        }

        return Http::response([
            'paging' => ['count' => 10, 'links' => [], 'start' => 0],
            'elements' => $asked
                ->filter(fn (string $urn) => isset($posts[$urn]['statistics']))
                ->map(fn (string $urn) => [
                    str_contains($urn, 'ugcPost') ? 'ugcPost' : 'share' => $urn,
                    'organizationalEntity' => ORGANIZATION,
                    'totalShareStatistics' => $posts[$urn]['statistics'],
                ])
                ->reverse()->values()->all(),
        ]);
    });
}

/** The URNs of a statistics request, by list parameter. */
function askedLists(string $url): array
{
    return collect(['shares', 'ugcPosts'])->mapWithKeys(fn (string $parameter) => [
        $parameter => preg_match("/[?&]{$parameter}=List\(([^)]*)\)/", $url, $m)
            ? array_map('urldecode', array_filter(explode(',', $m[1])))
            : [],
    ])->all();
}

function fetchPage(string ...$urns): MetricsResult
{
    return SocialMetrics::fetchPosts(array_map(
        fn (string $urn) => PostRef::make('linkedin', $urn, accountId: 1, accessToken: 'token', meta: ['organization_urn' => ORGANIZATION]),
        $urns,
    ));
}

/** @return Collection<int, string> the URLs sent to an endpoint */
function sentTo(string $endpoint): Collection
{
    return Http::recorded(fn (Request $r) => str_contains($r->url(), "/rest/{$endpoint}"))
        ->map(fn (array $pair) => $pair[0]->url())
        ->values();
}

it('reads a page share from the share statistics, likes and comments from socialActions', function () {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => online(30, 7), 'statistics' => SHARE_STATISTICS]]);

    $result = fetchPage($urn);
    $post = $result->postFor('linkedin', $urn);

    expect($result->errors)->toBeEmpty()
        ->and($post->views)->toBe(753)
        ->and($post->reach)->toBe(410)
        ->and($post->shares)->toBe(2)
        ->and($post->likes)->toBe(30)
        ->and($post->comments)->toBe(7)
        ->and($post->saves)->toBeNull()
        ->and($post->raw['shareStatistics'])->toMatchArray(['clickCount' => 11, 'engagement' => 0.05])
        ->and($post->raw['socialActions']['likesSummary']['totalLikes'])->toBe(30)
        ->and(sentTo('memberCreatorPostAnalytics'))->toBeEmpty()
        ->and(sentTo('posts/'))->toBeEmpty()
        ->and(sentTo('organizationalEntityShareStatistics')->sole())->toBe(
            'https://api.linkedin.com/rest/organizationalEntityShareStatistics?q=organizationalEntity'
            . '&organizationalEntity=' . urlencode(ORGANIZATION)
            . '&shares=List(' . urlencode($urn) . ')'
        );

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'organizationalEntityShareStatistics')
        && $r->hasHeader('X-Restli-Protocol-Version', '2.0.0')
        && $r->hasHeader('LinkedIn-Version', '202605')
        && $r->hasHeader('Authorization', 'Bearer token'));
});

it('reads a page ugcPost, with a null reach when LinkedIn does not give it', function () {
    $urn = pagePost('ugcPost');
    $statistics = SHARE_STATISTICS;
    unset($statistics['uniqueImpressionsCount']);
    fakePage([$urn => ['social' => online(30, 7), 'statistics' => $statistics]]);

    $post = fetchPage($urn)->postFor('linkedin', $urn);

    expect($post->views)->toBe(753)
        ->and($post->shares)->toBe(2)
        ->and($post->reach)->toBeNull()
        ->and(askedLists(sentTo('organizationalEntityShareStatistics')->sole()))->toBe(['shares' => [], 'ugcPosts' => [$urn]]);
});

it('reads a reach of 0 when LinkedIn leaves it out of a post without impressions', function () {
    $urn = pagePost('ugcPost');
    fakePage([$urn => ['social' => online(1), 'statistics' => [
        'shareCount' => 0, 'likeCount' => 1, 'engagement' => 0.0, 'clickCount' => 0, 'impressionCount' => 0, 'commentCount' => 0,
    ]]]);

    $post = fetchPage($urn)->postFor('linkedin', $urn);

    expect($post->views)->toBe(0)
        ->and($post->reach)->toBe(0)
        ->and($post->shares)->toBe(0)
        ->and($post->likes)->toBe(1)
        ->and(sentTo('posts/'))->toBeEmpty();
});

it('asks for several posts of a page in one request, each type in its own list', function () {
    $shares = [pagePost('share', n: 1), pagePost('share', n: 2)];
    $ugcPost = pagePost('ugcPost', n: 3);
    fakePage([
        $shares[0] => ['social' => online(), 'statistics' => ['impressionCount' => 10] + SHARE_STATISTICS],
        $ugcPost => ['social' => online(), 'statistics' => ['impressionCount' => 20] + SHARE_STATISTICS],
        $shares[1] => ['social' => online(), 'statistics' => ['impressionCount' => 30] + SHARE_STATISTICS],
    ]);

    $result = fetchPage($shares[0], $ugcPost, $shares[1]);

    expect(askedLists(sentTo('organizationalEntityShareStatistics')->sole()))->toBe(['shares' => $shares, 'ugcPosts' => [$ugcPost]])
        ->and($result->postFor('linkedin', $shares[0])->views)->toBe(10)
        ->and($result->postFor('linkedin', $ugcPost)->views)->toBe(20)
        ->and($result->postFor('linkedin', $shares[1])->views)->toBe(30);
});

it('never puts more posts in a request than LinkedIn puts elements in an answer', function () {
    $urns = array_map(fn (int $n) => pagePost('share', n: $n), range(1, 23));
    fakePage(array_fill_keys($urns, ['social' => online(), 'statistics' => SHARE_STATISTICS]));

    $result = fetchPage(...$urns);

    expect($result->posts)->toHaveCount(23)
        ->and($result->posts->pluck('views')->unique()->all())->toBe([753])
        ->and(sentTo('organizationalEntityShareStatistics')->map(fn (string $url) => count(askedLists($url)['shares']))->all())->toBe([10, 10, 3]);
});

it('reads zeros for a published post of the page without activity', function () {
    [$quiet, $active] = [pagePost('share', n: 1), pagePost('share', n: 2)];
    fakePage([
        $quiet => ['social' => online()],
        $active => ['social' => online(30, 7), 'statistics' => SHARE_STATISTICS],
    ]);

    $result = fetchPage($quiet, $active);
    $post = $result->postFor('linkedin', $quiet);

    expect($result->errors)->toBeEmpty()
        ->and($post->views)->toBe(0)
        ->and($post->reach)->toBe(0)
        ->and($post->shares)->toBe(0)
        ->and($post->likes)->toBe(0)
        ->and($post->comments)->toBe(0)
        ->and($post->saves)->toBeNull()
        ->and($post->raw['shareStatistics'])->toBe([])
        ->and($post->raw['posts'])->toBe(['author' => ORGANIZATION, 'lifecycleState' => 'PUBLISHED'])
        ->and($post->raw)->not->toHaveKey('shareStatistics_error')
        ->and($result->postFor('linkedin', $active)->views)->toBe(753)
        ->and(sentTo('posts/')->all())->toBe(['https://api.linkedin.com/rest/posts/' . urlencode($quiet)]);
});

it('reads zeros for a published post when LinkedIn has no activityIds for the lot', function () {
    $urn = pagePost('ugcPost');
    fakePage([$urn => ['social' => online()]], [400, ['message' => 'Unable to get activityIds from any of the given shares']]);

    $post = fetchPage($urn)->postFor('linkedin', $urn);

    expect($post->views)->toBe(0)
        ->and($post->reach)->toBe(0)
        ->and($post->shares)->toBe(0);
});

it('reads zeros for a published post whose likes are unknown', function () {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => REFUSED, 'post' => authored()]]);

    $post = fetchPage($urn)->postFor('linkedin', $urn);

    expect($post->views)->toBe(0)
        ->and($post->likes)->toBeNull()
        ->and($post->comments)->toBeNull();
});

it('never reads a zero for a missing post that is not proven quiet', function (array $post, array $social, string $reason) {
    [$missing, $active] = [pagePost('share', n: 1), pagePost('share', n: 2)];
    fakePage([
        $missing => ['social' => $social, 'post' => $post],
        $active => ['social' => online(30, 7), 'statistics' => SHARE_STATISTICS],
    ]);

    $result = fetchPage($missing, $active);
    $found = $result->postFor('linkedin', $missing);

    expect($result->errors)->toBeEmpty()
        ->and($found->views)->toBeNull()
        ->and($found->reach)->toBeNull()
        ->and($found->shares)->toBeNull()
        ->and($found->likes)->toBe($social[1]['likesSummary']['totalLikes'])
        ->and($found->raw['shareStatistics_error']['reason'])->toBe($reason)
        ->and($result->postFor('linkedin', $active)->views)->toBe(753);
})->with([
    'a member\'s own post' => [[403, ['status' => 403, 'code' => 'UGC_FORBIDDEN']], online(10), 'permission'],
    'another page\'s post' => [authored('urn:li:organization:999'), online(), 'configuration'],
    'not published' => [authored(state: 'DRAFT'), online(), 'unknown'],
    'an answer without author' => [[200, []], online(), 'unknown'],
    'throttled' => [[429, []], online(), 'rate_limited'],
    'server error' => [[503, []], online(), 'http_error'],
    'the page\'s, but with likes' => [authored(), online(1), 'unknown'],
    'the page\'s, but with comments' => [authored(), online(0, 1), 'unknown'],
]);

it('says whose post it is when it is not the page\'s', function () {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => online(), 'post' => authored('urn:li:organization:999')]]);

    expect(fetchPage($urn)->postFor('linkedin', $urn)->raw['shareStatistics_error']['message'])
        ->toContain('urn:li:organization:999', ORGANIZATION);
});

it('does not take a post for missing when the lot answers for a URN it does not know', function () {
    [$urn, $known] = [pagePost('ugcPost', n: 1), pagePost('share', n: 2)];
    $stranger = ['share' => 'urn:li:share:999', 'totalShareStatistics' => SHARE_STATISTICS];
    fakePage(
        array_fill_keys([$urn, $known], ['social' => online()]),
        [200, ['elements' => [$stranger, ['share' => $known, 'totalShareStatistics' => SHARE_STATISTICS]]]],
    );

    $result = fetchPage($urn, $known);
    $post = $result->postFor('linkedin', $urn);

    expect($post->views)->toBeNull()
        ->and($post->raw['shareStatistics_error']['reason'])->toBe('unknown')
        ->and($post->raw['shareStatistics_unmatched'])->toBe([$stranger])
        ->and($result->postFor('linkedin', $known)->views)->toBe(753);
});

it('does not read zeros from an element without counts', function () {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => online()]], [200, ['elements' => [['share' => $urn]]]]);

    $post = fetchPage($urn)->postFor('linkedin', $urn);

    expect($post->views)->toBeNull()
        ->and($post->raw['shareStatistics_error']['reason'])->toBe('unknown');
});

it('reports a deleted post as NotFound, asked alone', function () {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => GONE]]);

    $result = fetchPage($urn);
    $error = $result->errors->sole();

    expect($result->posts)->toBeEmpty()
        ->and($error->reason)->toBe(ErrorReason::NotFound)
        ->and($error->httpStatus)->toBe(404)
        ->and($error->nativeId)->toBe($urn);
});

it('reports a deleted post as NotFound, in a lot with others', function () {
    [$deleted, $active, $quiet] = [pagePost('share', n: 1), pagePost('ugcPost', n: 2), pagePost('share', n: 3)];
    fakePage([
        $deleted => ['social' => GONE],
        $active => ['social' => online(30, 7), 'statistics' => SHARE_STATISTICS],
        $quiet => ['social' => online()],
    ]);

    $result = fetchPage($deleted, $active, $quiet);

    expect($result->errors->sole()->nativeId)->toBe($deleted)
        ->and($result->errors->sole()->reason)->toBe(ErrorReason::NotFound)
        ->and($result->posts)->toHaveCount(2)
        ->and($result->postFor('linkedin', $active)->views)->toBe(753)
        ->and($result->postFor('linkedin', $quiet)->views)->toBe(0);
});

it('reports a deleted post as NotFound even when another source is throttled', function (array $post, ?array $statistics) {
    $urn = pagePost('share');
    fakePage([$urn => $post], $statistics);

    $result = fetchPage($urn);

    expect($result->posts)->toBeEmpty()
        ->and($result->errors->sole()->reason)->toBe(ErrorReason::NotFound);
})->with([
    'socialActions' => [['social' => [429, []], 'post' => GONE], null],
    'the statistics' => [['social' => GONE], [429, []]],
]);

it('reports the refusal when nothing can be read of a missing post', function () {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => REFUSED, 'post' => [403, ['message' => 'UGC_FORBIDDEN']]]]);

    $result = fetchPage($urn);

    expect($result->posts)->toBeEmpty()
        ->and($result->errors->sole()->reason)->toBe(ErrorReason::Permission)
        ->and($result->errors->sole()->message)->toContain('UGC_FORBIDDEN');
});

it('keeps views, reach and shares null for a post older than 12 months, without asking for them', function () {
    [$old, $recent] = [pagePost('share', '2025-12-21'), pagePost('share', '2025-12-23')];
    fakePage([
        $old => ['social' => online(30, 7), 'statistics' => SHARE_STATISTICS],
        $recent => ['social' => online()],
    ]);

    $result = fetchPage($old, $recent);
    $post = $result->postFor('linkedin', $old);

    expect($result->errors)->toBeEmpty()
        ->and($post->views)->toBeNull()
        ->and($post->reach)->toBeNull()
        ->and($post->shares)->toBeNull()
        ->and($post->likes)->toBe(30)
        ->and($post->comments)->toBe(7)
        ->and($post->raw['shareStatistics_error'])->toMatchArray(['status' => null, 'reason' => 'unsupported'])
        ->and($post->raw['shareStatistics_error']['message'])->toContain('12 months')
        ->and($result->postFor('linkedin', $recent)->views)->toBe(0)
        ->and(askedLists(sentTo('organizationalEntityShareStatistics')->sole())['shares'])->toBe([$recent]);
});

it('reports why socialActions failed for a post older than 12 months', function (array $social, ErrorReason $reason) {
    $urn = pagePost('share', '2024-01-01');
    fakePage([$urn => ['social' => $social]]);

    $result = fetchPage($urn);

    expect($result->posts)->toBeEmpty()
        ->and($result->errors->sole()->reason)->toBe($reason)
        ->and(sentTo('organizationalEntityShareStatistics'))->toBeEmpty();
})->with([
    'deleted' => [GONE, ErrorReason::NotFound],
    'refused' => [REFUSED, ErrorReason::Permission],
]);

it('keeps likes and comments when the statistics are refused', function () {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => online(30, 7)]], REFUSED);

    $result = fetchPage($urn);
    $post = $result->postFor('linkedin', $urn);

    expect($result->errors)->toBeEmpty()
        ->and($post->likes)->toBe(30)
        ->and($post->comments)->toBe(7)
        ->and($post->views)->toBeNull()
        ->and($post->reach)->toBeNull()
        ->and($post->shares)->toBeNull()
        ->and($post->raw)->not->toHaveKey('shareStatistics')
        ->and($post->raw['shareStatistics_error'])->toMatchArray(['status' => 403, 'reason' => 'permission']);
});

it('reports one error for each post when both sources fail', function (array $statistics, array $social, ErrorReason $reason) {
    $urns = [pagePost('share', n: 1), pagePost('ugcPost', n: 2)];
    fakePage(array_fill_keys($urns, ['social' => $social]), $statistics);

    $result = fetchPage(...$urns);

    expect($result->posts)->toBeEmpty()
        ->and($result->errors->pluck('nativeId')->all())->toBe($urns)
        ->and($result->errors->pluck('reason')->all())->toBe([$reason, $reason]);
})->with([
    'both refused' => [REFUSED, REFUSED, ErrorReason::Permission],
    'refused, and the post is gone' => [REFUSED, GONE, ErrorReason::NotFound],
    'throttled, then refused' => [[429, []], REFUSED, ErrorReason::RateLimited],
    'token expired' => [[401, []], [401, []], ErrorReason::NeedsReconnect],
]);

it('does not read zeros from an answer it does not know', function (array $statistics, ?int $status) {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => online(30, 7)]], $statistics);

    $post = fetchPage($urn)->postFor('linkedin', $urn);

    expect($post->views)->toBeNull()
        ->and($post->likes)->toBe(30)
        ->and($post->raw['shareStatistics_error'])->toMatchArray(['status' => $status, 'reason' => 'unknown']);
})->with([
    'another 400' => [[400, ['code' => 'QUERY_PARAM_NOT_ALLOWED', 'message' => 'Query parameters not allowed']], 400],
    'a 200 without elements' => [[200, []], 200],
]);

it('falls back to likeCount, never below zero, and commentCount', function (int $likeCount, int $likes) {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => REFUSED, 'statistics' => ['likeCount' => $likeCount] + SHARE_STATISTICS]]);

    $result = fetchPage($urn);
    $post = $result->postFor('linkedin', $urn);

    expect($result->errors)->toBeEmpty()
        ->and($post->likes)->toBe($likes)
        ->and($post->comments)->toBe(4)
        ->and($post->views)->toBe(753)
        ->and($post->raw['shareStatistics']['likeCount'])->toBe($likeCount)
        ->and($post->raw['socialActions_error']['reason'])->toBe('permission');
})->with(['negative' => [-1, 0], 'positive' => [15, 15]]);

it('reads any negative count as 0 and keeps it in raw', function () {
    $urn = pagePost('share');
    $negative = array_map(fn () => -1, SHARE_STATISTICS);
    fakePage([$urn => ['social' => REFUSED, 'statistics' => $negative]]);

    $post = fetchPage($urn)->postFor('linkedin', $urn);

    expect([$post->views, $post->reach, $post->shares, $post->likes, $post->comments])->toBe([0, 0, 0, 0, 0])
        ->and($post->raw['shareStatistics'])->toBe($negative);
});

it('prefers socialActions to a negative likeCount', function () {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => online(3), 'statistics' => ['likeCount' => -1] + SHARE_STATISTICS]]);

    expect(fetchPage($urn)->postFor('linkedin', $urn)->likes)->toBe(3);
});

it('leaves a URN of another type out of the request, so it cannot fail the lot', function () {
    $activity = 'urn:li:activity:7400000000000000001';
    $share = pagePost('share');
    fakePage([
        $activity => ['social' => online(5, 1)],
        $share => ['social' => online(), 'statistics' => SHARE_STATISTICS],
    ]);

    $result = fetchPage($activity, $share);
    $post = $result->postFor('linkedin', $activity);

    expect($post->likes)->toBe(5)
        ->and($post->views)->toBeNull()
        ->and($post->raw['shareStatistics_error']['reason'])->toBe('unsupported')
        ->and($result->postFor('linkedin', $share)->views)->toBe(753)
        ->and(sentTo('organizationalEntityShareStatistics')->sole())->not->toContain('activity');
});

it('finds the page in accountId, the ref meta or the resolver meta', function (PostRef $ref, array $resolved) {
    fakePage([$ref->nativeId => ['social' => online(), 'statistics' => SHARE_STATISTICS]]);

    $result = SocialMetrics::fetchPosts([$ref], fn () => new ResolvedAccount('token', $resolved));

    expect($result->posts->sole()->views)->toBe(753)
        ->and(sentTo('organizationalEntityShareStatistics')->sole())->toContain('organizationalEntity=' . urlencode(ORGANIZATION));
})->with([
    'accountId' => fn () => [PostRef::make('linkedin', pagePost('share'), ORGANIZATION), []],
    'ref meta' => fn () => [PostRef::make('linkedin', pagePost('share'), 1, meta: ['organization_urn' => ORGANIZATION]), ['organization_urn' => null]],
    'resolver meta' => fn () => [PostRef::make('linkedin', pagePost('share'), 1), ['organization_urn' => ORGANIZATION]],
]);

it('reads two pages of one account each against its own page', function () {
    [$a, $b] = [pagePost('share', n: 1), pagePost('share', n: 2)];
    fakePage(array_fill_keys([$a, $b], ['social' => online(), 'statistics' => SHARE_STATISTICS]));

    SocialMetrics::fetchPosts([
        PostRef::make('linkedin', $a, 1, 'token', ['organization_urn' => 'urn:li:organization:1']),
        PostRef::make('linkedin', $b, 1, 'token', ['organization_urn' => 'urn:li:organization:2']),
    ]);

    $sent = sentTo('organizationalEntityShareStatistics');

    expect($sent)->toHaveCount(2)
        ->and($sent[0])->toContain(urlencode('urn:li:organization:1') . '&', urlencode($a))
        ->and($sent[1])->toContain(urlencode('urn:li:organization:2') . '&', urlencode($b));
});

it('still reads a member\'s posts from memberCreatorPostAnalytics', function (string|int $accountId, array $meta) {
    $urn = pagePost('share');
    Http::fake([
        '*/rest/memberCreatorPostAnalytics*' => Http::response(['elements' => [['count' => 9]]]),
        '*' => Http::response([], 500),
    ]);

    $post = SocialMetrics::fetchPosts([PostRef::make('linkedin', $urn, $accountId, 'token', $meta)])->postFor('linkedin', $urn);

    expect($post->views)->toBe(9)
        ->and($post->saves)->toBe(9)
        ->and(sentTo('memberCreatorPostAnalytics'))->toHaveCount(6)
        ->and(sentTo('organizationalEntityShareStatistics'))->toBeEmpty()
        ->and(sentTo('socialActions'))->toBeEmpty();
})->with([
    'person URN' => ['urn:li:person:abc123', []],
    'person URN, with a page in meta' => ['urn:li:person:abc123', ['organization_urn' => ORGANIZATION]],
    'member URN' => ['urn:li:member:9', []],
    'own label' => [1, []],
    'is_person' => [1, ['is_person' => true]],
]);

it('reads a post flagged is_person as the member\'s, whatever page comes with it', function (array $inline, array $resolved) {
    $urn = pagePost('share');
    Http::fake([
        '*/rest/memberCreatorPostAnalytics*' => Http::response(['elements' => [['count' => 9]]]),
        '*' => Http::response([], 500),
    ]);

    $post = SocialMetrics::fetchPosts(
        [PostRef::make('linkedin', $urn, 1, meta: $inline)],
        fn () => new ResolvedAccount('token', $resolved),
    )->postFor('linkedin', $urn);

    expect($post->views)->toBe(9)
        ->and(sentTo('organizationalEntityShareStatistics'))->toBeEmpty();
})->with([
    'both on the ref' => [['is_person' => true, 'organization_urn' => ORGANIZATION], []],
    'both from the resolver' => [[], ['is_person' => true, 'organization_urn' => ORGANIZATION]],
    'flag on the ref, page from the resolver' => [['is_person' => true], ['organization_urn' => ORGANIZATION]],
]);

it('reads a post as the page\'s when is_person does not say otherwise', function (string|int $accountId, array $inline, array $resolved) {
    $urn = pagePost('share');
    fakePage([$urn => ['social' => online(), 'statistics' => SHARE_STATISTICS]]);

    $post = SocialMetrics::fetchPosts(
        [PostRef::make('linkedin', $urn, $accountId, meta: $inline)],
        fn () => new ResolvedAccount('token', $resolved),
    )->postFor('linkedin', $urn);

    expect($post->views)->toBe(753)
        ->and(sentTo('memberCreatorPostAnalytics'))->toBeEmpty();
})->with([
    'the ref names a page, the resolver says the account is a person' => [1, ['organization_urn' => ORGANIZATION], ['is_person' => true]],
    'is_person is false' => [1, ['is_person' => false, 'organization_urn' => ORGANIZATION], []],
    'the accountId is the page URN' => [ORGANIZATION, ['is_person' => true], []],
]);

it('reads the personal and the page posts of one account each their own way', function () {
    [$personal, $page] = [pagePost('share', n: 1), pagePost('share', n: 2)];
    Http::fake(fn (Request $request) => match (true) {
        str_contains($request->url(), 'memberCreatorPostAnalytics') => Http::response(['elements' => [['count' => 9]]]),
        str_contains($request->url(), 'socialActions') => Http::response(online()[1]),
        default => Http::response(['elements' => [['share' => $page, 'totalShareStatistics' => SHARE_STATISTICS]]]),
    });

    $result = SocialMetrics::fetchPosts([
        PostRef::make('linkedin', $page, 1),
        PostRef::make('linkedin', $personal, 1, meta: ['is_person' => true]),
    ], fn () => new ResolvedAccount('token', ['organization_urn' => ORGANIZATION]));

    expect($result->postFor('linkedin', $page)->views)->toBe(753)
        ->and($result->postFor('linkedin', $personal)->views)->toBe(9);
});
