<?php

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Pr4w\SocialMetrics\Data\DriverResult;
use Pr4w\SocialMetrics\Drivers\AbstractDriver;
use Pr4w\SocialMetrics\Facades\SocialMetrics;
use Pr4w\SocialMetrics\Support\AccountRef;
use Pr4w\SocialMetrics\Support\MetricsContext;
use Pr4w\SocialMetrics\Support\PostRef;
use Pr4w\SocialMetrics\Support\ResolvedAccount;

const PAGE_A = 'urn:li:organization:1001';
const PAGE_B = 'urn:li:organization:1002';

/**
 * Run the refs through a driver that only records its calls.
 *
 * @return Collection<int, array{ids: array, meta: array}>
 */
function recordedCalls(array $refs, ?Closure $resolver = null): Collection
{
    $calls = collect();

    SocialMetrics::extend('recorder', fn () => new class($calls) extends AbstractDriver
    {
        public function __construct(private Collection $calls) {}

        public function platform(): string
        {
            return 'recorder';
        }

        public function fetchPostMetrics(array $nativeIds, MetricsContext $context): DriverResult
        {
            $this->calls->push(['ids' => $nativeIds, 'meta' => $context->meta]);

            return new DriverResult;
        }
    });

    SocialMetrics::fetchPosts($refs, $resolver);

    return $calls;
}

it('keeps the posts of one page in one call', function () {
    $calls = recordedCalls([
        PostRef::make('recorder', 'a1', accountId: 1, accessToken: 'token', meta: ['organization_urn' => PAGE_A]),
        PostRef::make('recorder', 'a2', accountId: 1, accessToken: 'token', meta: ['organization_urn' => PAGE_A]),
    ]);

    expect($calls->all())->toBe([['ids' => ['a1', 'a2'], 'meta' => ['organization_urn' => PAGE_A]]]);
});

it('gives each page its own call when the refs share an account or a token', function (?int $accountId) {
    $calls = recordedCalls([
        PostRef::make('recorder', 'personal', $accountId, 'token'),
        PostRef::make('recorder', 'a1', $accountId, 'token', ['organization_urn' => PAGE_A]),
        PostRef::make('recorder', 'b1', $accountId, 'token', ['organization_urn' => PAGE_B]),
        PostRef::make('recorder', 'a2', $accountId, 'token', ['organization_urn' => PAGE_A]),
    ]);

    expect($calls->all())->toBe([
        ['ids' => ['personal'], 'meta' => []],
        ['ids' => ['a1', 'a2'], 'meta' => ['organization_urn' => PAGE_A]],
        ['ids' => ['b1'], 'meta' => ['organization_urn' => PAGE_B]],
    ]);
})->with(['same accountId' => 1, 'no accountId' => null]);

it('does not split a group on any other meta key', function () {
    $calls = recordedCalls([
        PostRef::make('recorder', 'p1', accountId: 1, accessToken: 'token', meta: ['note' => 'x']),
        PostRef::make('recorder', 'p2', accountId: 1, accessToken: 'token', meta: ['note' => 'y']),
    ]);

    expect($calls->sole()['ids'])->toBe(['p1', 'p2']);
});

it('keeps the member\'s own posts apart from the page\'s', function () {
    $calls = recordedCalls([
        PostRef::make('recorder', 'page', accountId: 1),
        PostRef::make('recorder', 'personal', accountId: 1, meta: ['is_person' => true]),
    ], fn () => new ResolvedAccount('token', ['organization_urn' => PAGE_A]));

    expect($calls->all())->toEqual([
        ['ids' => ['page'], 'meta' => ['organization_urn' => PAGE_A]],
        ['ids' => ['personal'], 'meta' => ['organization_urn' => PAGE_A, 'is_person' => true]],
    ]);
});

it('sets the resolver\'s is_person aside for a ref that names its page', function () {
    $calls = recordedCalls(
        [PostRef::make('recorder', 'a1', accountId: 1, meta: ['organization_urn' => PAGE_A])],
        fn () => new ResolvedAccount('token', ['is_person' => true]),
    );

    expect($calls->sole()['meta'])->toBe(['organization_urn' => PAGE_A]);
});

it('still lets the resolver\'s meta replace every other key of a ref', function () {
    // facebook_content is per post: kept, the first ref's would apply to the whole account
    $calls = recordedCalls([
        PostRef::make('recorder', 'reel', accountId: 1, meta: ['facebook_content' => 'reel', 'page_id' => 'inline']),
        PostRef::make('recorder', 'text', accountId: 1),
    ], fn () => new ResolvedAccount('token', ['page_id' => 'resolved']));

    expect($calls->all())->toBe([['ids' => ['reel', 'text'], 'meta' => ['page_id' => 'resolved']]]);
});

it('still reads an account with the resolver\'s meta', function () {
    Http::fake(['*' => Http::response(['firstDegreeSize' => 5])]);

    $result = SocialMetrics::fetchAccounts(
        [AccountRef::make('linkedin', 1, meta: ['organization_urn' => PAGE_A])],
        fn () => new ResolvedAccount('token', ['organization_urn' => PAGE_B]),
    );

    expect($result->accounts->sole()->accountId)->toBe(PAGE_B);
});

it('keeps the page of a ref when the resolver returns its own meta', function (array $resolved, array $expected) {
    $calls = recordedCalls(
        [PostRef::make('recorder', 'a1', accountId: 1, meta: ['organization_urn' => PAGE_A])],
        fn () => new ResolvedAccount('token', $resolved),
    );

    expect($calls->sole()['meta'])->toEqual($expected);
})->with([
    'other keys' => [['channel_id' => 'UC1'], ['organization_urn' => PAGE_A, 'channel_id' => 'UC1']],
    'an empty organization_urn' => [['organization_urn' => null], ['organization_urn' => PAGE_A]],
    'another page' => [['organization_urn' => PAGE_B], ['organization_urn' => PAGE_A]],
]);

it('takes the page from the resolver when the ref has none', function (array $inline) {
    $calls = recordedCalls(
        [PostRef::make('recorder', 'b1', accountId: 1, meta: $inline)],
        fn () => new ResolvedAccount('token', ['organization_urn' => PAGE_B]),
    );

    expect($calls->sole()['meta'])->toEqual(['organization_urn' => PAGE_B]);
})->with(['no meta' => [[]], 'an empty organization_urn' => [['organization_urn' => null]]]);
