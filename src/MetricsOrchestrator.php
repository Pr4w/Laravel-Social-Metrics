<?php

namespace Pr4w\SocialMetrics;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Pr4w\SocialMetrics\Contracts\MetricsDriver;
use Pr4w\SocialMetrics\Contracts\TokenResolver;
use Pr4w\SocialMetrics\Data\DriverResult;
use Pr4w\SocialMetrics\Data\MetricsError;
use Pr4w\SocialMetrics\Data\MetricsResult;
use Pr4w\SocialMetrics\Enums\ErrorReason;
use Pr4w\SocialMetrics\Enums\MetricScope;
use Pr4w\SocialMetrics\Events\AccountMetricsFetched;
use Pr4w\SocialMetrics\Events\MetricsFetchFailed;
use Pr4w\SocialMetrics\Events\MetricsRunCompleted;
use Pr4w\SocialMetrics\Events\PostMetricsFetched;
use Pr4w\SocialMetrics\Support\AccountRef;
use Pr4w\SocialMetrics\Support\MetricsContext;
use Pr4w\SocialMetrics\Support\PostRef;
use Pr4w\SocialMetrics\Support\ResolvedAccount;
use Throwable;

/**
 * Groups refs by platform + account, dispatches to drivers, aggregates results
 * and fires events. Auth-agnostic: tokens come from the ref/account itself or
 * from a caller-supplied resolver. This package depends on no auth provider.
 */
class MetricsOrchestrator
{
    private TokenResolver|Closure|null $resolver = null;

    public function __construct(
        private DriverManager $drivers,
        private Dispatcher $events,
    ) {}

    public function driver(string $platform): MetricsDriver
    {
        return $this->drivers->driver($platform);
    }

    public function extend(string $platform, Closure $callback): self
    {
        $this->drivers->extend($platform, $callback);

        return $this;
    }

    /** Set a default token resolver used when a ref/account has no inline token. */
    public function resolveAccountsUsing(TokenResolver|Closure $resolver): self
    {
        $this->resolver = $resolver;

        return $this;
    }

    /**
     * Fetch post-level metrics.
     *
     * Refs are grouped by platform, then by account: each account has its own
     * token and batch endpoints take one token per request, so account is the
     * grouping unit (and, within it, a LinkedIn page: see groupKey). A token is
     * taken from the ref's accessToken if present, otherwise from the resolver.
     *
     * @param  iterable<PostRef>  $refs
     */
    public function fetchPosts(iterable $refs, TokenResolver|Closure|null $resolver = null): MetricsResult
    {
        $result = new MetricsResult;
        $resolver ??= $this->resolver;

        foreach (collect($refs)->groupBy('platform') as $platform => $platformRefs) {
            $driver = $this->resolveDriver($platform);

            if (! $driver) {
                $this->record($result, $this->configError($platform, MetricScope::Post, "No driver registered for [{$platform}]."));

                continue;
            }

            $groups = $platformRefs->groupBy(fn (PostRef $r) => $this->groupKey($r));

            foreach ($groups as $group) {
                /** @var PostRef $first */
                $first = $group->first();
                $ids = $group->pluck('nativeId')->unique()->values()->all();

                $context = $this->buildContext(
                    $platform, $driver, $first->accountId, $first->accessToken, $first->meta, $resolver, $result, MetricScope::Post,
                );

                if ($context === null) {
                    continue; // auth/config failure already recorded
                }

                $this->runPostFetch($driver, $ids, $context, $result);
            }
        }

        $this->dispatch(new MetricsRunCompleted($result));

        return $result;
    }

    /**
     * Fetch account-level metrics for the given accounts. There is no implicit
     * "all accounts": enumerate the accounts you care about yourself and hand
     * them in, since this package does not own an account store.
     *
     * @param  iterable<AccountRef>  $accounts
     */
    public function fetchAccounts(iterable $accounts, TokenResolver|Closure|null $resolver = null): MetricsResult
    {
        $result = new MetricsResult;
        $resolver ??= $this->resolver;

        foreach ($accounts as $ref) {
            $driver = $this->resolveDriver($ref->platform);

            if (! $driver || ! $driver->supportsAccountMetrics()) {
                continue;
            }

            $context = $this->buildContext(
                $ref->platform, $driver, $ref->accountId, $ref->accessToken, $ref->meta, $resolver, $result, MetricScope::Account,
            );

            if ($context === null) {
                continue;
            }

            try {
                $dr = $driver->fetchAccountMetrics($context);
            } catch (Throwable $e) {
                $this->record($result, new MetricsError(
                    $ref->platform, MetricScope::Account, null, ErrorReason::DriverError, $e->getMessage(),
                ), $ref->accountId);

                continue;
            }

            $this->mergeAccount($dr, $ref->accountId, $result);
        }

        $this->dispatch(new MetricsRunCompleted($result));

        return $result;
    }

    /**
     * The account, plus whose post the ref says it is: a LinkedIn page's or the
     * member's own. A group runs with the meta of its first ref, and one member's
     * token can read their posts and several pages': in one group they would all
     * be read as the first one. Other meta keys don't split a group, so batch
     * endpoints keep their batches.
     */
    private function groupKey(PostRef $ref): string
    {
        $account = $ref->accountId ?? $ref->accessToken ?? '';
        $page = $ref->meta['organization_urn'] ?? $ref->meta['urn'] ?? '';
        $person = isset($ref->meta['is_person']) ? (int) (bool) $ref->meta['is_person'] : '';

        return "{$account}|{$page}|{$person}";
    }

    /**
     * The meta of a resolved account. The resolver's replaces the inline one, except
     * for whose post it is (see groupKey): the ref knows it, the account doesn't. A
     * page named by the ref also sets aside the resolver's is_person, which is about
     * the account. Null inline values say nothing.
     */
    private function resolvedMeta(array $resolved, array $inline, MetricScope $scope): array
    {
        if ($resolved === [] || $scope !== MetricScope::Post) {
            return $resolved ?: $inline;
        }

        $owner = array_filter(
            array_intersect_key($inline, array_flip(['organization_urn', 'urn', 'is_person'])),
            fn ($value) => $value !== null,
        );

        if (isset($owner['organization_urn']) || isset($owner['urn'])) {
            unset($resolved['is_person']);
        }

        return $owner + $resolved;
    }

    /**
     * Build a context, resolving a token where the driver needs one. Returns
     * null (and records an error) when auth cannot be satisfied.
     */
    private function buildContext(
        string $platform,
        MetricsDriver $driver,
        string|int|null $accountId,
        ?string $inlineToken,
        array $inlineMeta,
        TokenResolver|Closure|null $resolver,
        MetricsResult $result,
        MetricScope $scope,
    ): ?MetricsContext {
        $config = $this->driverConfig($platform);

        // Tokenless-capable drivers (e.g. YouTube): a token is never required,
        // but one may still be supplied to unlock an OAuth path (YouTube's
        // channels.list?mine=true). A resolver may also provide meta (channel_id,
        // etc.). Inline values win; the resolver fills the gap when nothing inline.
        if (! $driver->requiresAccount()) {
            $meta = $inlineMeta;
            $token = $inlineToken;

            if ($inlineToken === null && $inlineMeta === [] && $resolver) {
                $resolved = $this->tryResolve($resolver, $platform, $accountId);
                $meta = $resolved?->meta ?? [];
                $token = $resolved?->accessToken;
            }

            return new MetricsContext($platform, $token, $accountId, $meta, $config);
        }

        if ($inlineToken !== null) {
            return new MetricsContext($platform, $inlineToken, $accountId, $inlineMeta, $config);
        }

        $label = $accountId ?? 'default';

        if (! $resolver) {
            $this->record($result, $this->configError(
                $platform, $scope,
                "No access token for [{$platform}] account [{$label}]. Provide an inline accessToken or a token resolver.",
            ), $accountId);

            return null;
        }

        try {
            $resolved = $this->invokeResolver($resolver, $platform, $accountId);
        } catch (Throwable $e) {
            $this->record($result, new MetricsError(
                $platform, MetricScope::Account, null, ErrorReason::NeedsReconnect, $e->getMessage(),
            ), $accountId);

            return null;
        }

        if ($resolved === null || $resolved->accessToken === null) {
            $this->record($result, new MetricsError(
                $platform, MetricScope::Account, null, ErrorReason::NeedsReconnect,
                "No valid token resolved for [{$platform}] account [{$label}].",
            ), $accountId);

            return null;
        }

        return new MetricsContext(
            $platform, $resolved->accessToken, $accountId, $this->resolvedMeta($resolved->meta, $inlineMeta, $scope), $config,
        );
    }

    private function tryResolve(TokenResolver|Closure $resolver, string $platform, string|int|null $accountId): ?ResolvedAccount
    {
        try {
            return $this->invokeResolver($resolver, $platform, $accountId);
        } catch (Throwable) {
            return null;
        }
    }

    private function invokeResolver(TokenResolver|Closure $resolver, string $platform, string|int|null $accountId): ?ResolvedAccount
    {
        return $resolver instanceof TokenResolver
            ? $resolver->resolve($platform, $accountId)
            : ($resolver)($platform, $accountId);
    }

    private function runPostFetch(MetricsDriver $driver, array $ids, MetricsContext $context, MetricsResult $result): void
    {
        if (empty($ids)) {
            return;
        }

        try {
            $dr = $driver->fetchPostMetrics($ids, $context);
        } catch (Throwable $e) {
            $this->record($result, new MetricsError(
                $context->platform, MetricScope::Post, null, ErrorReason::DriverError, $e->getMessage(),
            ), $context->accountId);

            return;
        }

        $this->mergePosts($dr, $context, $result);
    }

    private function resolveDriver(string $platform): ?MetricsDriver
    {
        try {
            return $this->drivers->driver($platform);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
    }

    private function driverConfig(string $platform): array
    {
        return config("social-metrics.drivers.{$platform}", []);
    }

    private function mergePosts(DriverResult $dr, MetricsContext $context, MetricsResult $result): void
    {
        foreach ($dr->posts as $metrics) {
            $result->posts->push($metrics);
            $this->dispatch(new PostMetricsFetched($metrics, $context->accountId));
        }

        foreach ($dr->errors as $error) {
            $result->errors->push($error);
            $this->dispatch(new MetricsFetchFailed($error, $context->accountId));
        }
    }

    private function mergeAccount(DriverResult $dr, string|int|null $accountId, MetricsResult $result): void
    {
        if ($dr->account) {
            $result->accounts->push($dr->account);
            $this->dispatch(new AccountMetricsFetched($dr->account, $accountId));
        }

        foreach ($dr->errors as $error) {
            $result->errors->push($error);
            $this->dispatch(new MetricsFetchFailed($error, $accountId));
        }
    }

    private function configError(string $platform, MetricScope $scope, string $message): MetricsError
    {
        return new MetricsError($platform, $scope, null, ErrorReason::Configuration, $message);
    }

    private function record(MetricsResult $result, MetricsError $error, string|int|null $accountId = null): void
    {
        $result->errors->push($error);
        $this->dispatch(new MetricsFetchFailed($error, $accountId));
    }

    private function dispatch(object $event): void
    {
        if (config('social-metrics.events', true)) {
            $this->events->dispatch($event);
        }
    }
}
