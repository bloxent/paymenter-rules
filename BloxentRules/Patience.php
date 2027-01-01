<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use App\Jobs\Server\SuspendJob;
use App\Jobs\Server\TerminateJob;
use App\Models\Category;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use Carbon\CarbonInterface;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Paymenter\Extensions\Others\BloxentRules\Models\Grace;

/**
 * Days of grace for single products and categories. Paymenter knows only one number for the whole shop, and we leave its clock as it is:
 * for longer times we hold its hand, for shorter ones we come first.
 */
class Patience
{
    private const string SCOPE = 'bxrules-patience';

    /** Ending a server deletes it. So it has been off for at least so many days before. */
    private const int BETWEEN = 2;

    public static function listen(): void
    {
        // Paymenter has a hold for turning off, but none for ending: while its clock runs, it does not see those that still have time.
        Event::listen(CommandStarting::class, fn (CommandStarting $e) => $e->command === 'app:cron-job' ? self::cover() : null);
        Event::listen(CommandFinished::class, fn (CommandFinished $e) => $e->command === 'app:cron-job' ? self::uncover() : null);
    }

    public static function off(): int
    {
        return (int) config('settings.cronjob_order_suspend', 2);
    }

    public static function end(): int
    {
        return (int) config('settings.cronjob_order_terminate', 14);
    }

    /** @return array<int, array{off: int, end: int}> product => days, only for those with their own */
    public static function map(): array
    {
        $own = Grace::all();
        if ($own->isEmpty()) {
            return [];
        }
        $parents = Category::pluck('parent_id', 'id');
        $products = $own->whereNotNull('product_id')->keyBy('product_id');
        $categories = $own->whereNotNull('category_id')->keyBy('category_id');
        $map = [];
        foreach (Product::pluck('category_id', 'id') as $product => $category) {
            // The nearest word counts, for each of the two numbers by itself.
            $some = [$products[$product] ?? null];
            for ($up = $category, $deep = 0; $up && $deep < 20; $up = $parents[$up] ?? null, $deep++) {
                $some[] = $categories[$up] ?? null;
            }
            $some = collect($some)->filter();
            if ($some->isNotEmpty()) {
                $off = $some->first(fn (Grace $one): bool => $one->off !== null)->off ?? self::off();
                $map[$product] = ['off' => $off, 'end' => max($off + self::BETWEEN, $some->first(fn (Grace $one): bool => $one->end !== null)->end ?? self::end())];
            }
        }

        return $map;
    }

    /** The day a service is turned off when nobody pays. */
    public static function day(Service $service): ?CarbonInterface
    {
        if (! $service->expires_at) {
            return null;
        }
        $day = $service->expires_at->copy()->addDays(self::map()[$service->product_id]['off'] ?? self::off());

        return $service->suspend_hold_until?->gt($day) ? $service->suspend_hold_until : $day;
    }

    private static function cover(): void
    {
        $longer = collect(self::map())->filter(fn (array $one): bool => $one['end'] > self::end())->map(fn (array $one): int => $one['end']);
        $longer->isEmpty() || Service::addGlobalScope(self::SCOPE, fn (Builder $query) => $query->whereNot(function (Builder $query) use ($longer): void {
            $at = fn (string $column): string => $query->getModel()->qualifyColumn($column);
            $query->where($at('status'), Service::STATUS_SUSPENDED)->where(function (Builder $query) use ($longer, $at): void {
                foreach ($longer->groupBy(fn (int $days): int => $days, true) as $days => $some) {
                    $query->orWhere(fn (Builder $one) => $one->whereIn($at('product_id'), $some->keys()->all())->where($at('expires_at'), '>=', now()->subDays($days)));
                }
            });
        }));
    }

    private static function uncover(): void
    {
        $all = Service::getAllGlobalScopes();
        unset($all[Service::class][self::SCOPE]);
        Service::setAllGlobalScopes($all);
    }

    /** What is turned off sooner than Paymenter does it. */
    private static function early(array $products, int $days): Builder
    {
        return Service::whereIn('product_id', $products)->where('status', Service::STATUS_ACTIVE)->where('expires_at', '<', now()->subDays($days))
            ->where(fn (Builder $query) => $query->whereNull('suspend_hold_until')->orWhere('suspend_hold_until', '<', now()));
    }

    /** How many services would be turned off within the hour with this number. */
    public static function many(?int $product, ?int $category, int $days): int
    {
        $products = $product ? [$product] : Product::whereIn('category_id', self::under($category))->pluck('id')->all();

        return self::early($products, $days)->count();
    }

    private static function under(?int $category): array
    {
        $all = $next = array_filter([$category]);
        while ($next && count($all) < 1000) {
            $next = Category::whereIn('parent_id', $next)->whereNotIn('id', $all)->pluck('id')->all();
            $all = [...$all, ...$next];
        }

        return $all;
    }

    /** Once an hour. */
    public static function clock(): void
    {
        Cache::add('bxrules:patience', 1, 3540) && self::sweep();
    }

    public static function sweep(): void
    {
        foreach (collect(self::map())->groupBy(fn (array $one): string => "$one[off] $one[end]", true) as $same) {
            ['off' => $off, 'end' => $end] = $same->first();
            $products = $same->keys()->all();
            if ($off > self::off()) {
                // A day ahead, so that the clock of Paymenter never comes first. Never shorter than somebody else has promised.
                Service::whereIn('product_id', $products)->where('status', Service::STATUS_ACTIVE)->where('expires_at', '<', now()->addDay())->where('expires_at', '>=', today()->subDays($off))->eachById(function (Service $one) use ($off): void {
                    $until = $one->expires_at->copy()->addDays($off);
                    ! $one->suspend_hold_until || $one->suspend_hold_until->lt($until) ? $one->updateQuietly(['suspend_hold_until' => $until]) : null;
                });
            } elseif ($off < self::off()) {
                self::early($products, $off)->eachById(function (Service $one): void {
                    SuspendJob::dispatch($one);
                    $one->update(['status' => Service::STATUS_SUSPENDED]);
                });
            }
            if ($end < self::end()) {
                Service::whereIn('product_id', $products)->where('status', Service::STATUS_SUSPENDED)->where('expires_at', '<', now()->subDays($end))->where('updated_at', '<', now()->subDays(self::BETWEEN))->eachById(function (Service $one): void {
                    TerminateJob::dispatch($one);
                    $one->update(['status' => Service::STATUS_CANCELLED]);
                    $one->invoices()->where('status', Invoice::STATUS_PENDING)->get()->each->update(['status' => Invoice::STATUS_CANCELLED]);
                    $one->product->stock === null || $one->product->increment('stock', $one->quantity);
                });
            }
        }
    }
}
