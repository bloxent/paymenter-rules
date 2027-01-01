<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Extension;
use App\Helpers\ExtensionHelper;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schedule;
use Paymenter\Extensions\Others\BloxentRules\Models\Grace;
use Paymenter\Extensions\Others\BloxentRules\Models\Post;
use Paymenter\Extensions\Others\BloxentRules\Models\Rule;
use Paymenter\Extensions\Others\BloxentRules\Models\Run;

#[ExtensionMeta(
    name: 'Rules',
    description: 'When this happens, then do that: letters, tickets, credit, late charges, a new try of a payment and signed messages. With days of grace for each product.',
    version: '1.1.0',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-rules',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48cGF0aCBkPSJNMzggNjRINjJNNjIgNjRDNzggNjQgNzIgMzIgOTAgMzJNNjIgNjRDNzggNjQgNzIgOTYgOTAgOTYiIHN0cm9rZT0iIzU3NTE5OSIgc3Ryb2tlLXdpZHRoPSI5IiBzdHJva2UtbGluZWNhcD0icm91bmQiIHN0cm9rZS1saW5lam9pbj0icm91bmQiIGZpbGw9Im5vbmUiLz48cmVjdCB4PSI4IiB5PSI0MiIgd2lkdGg9IjQ0IiBoZWlnaHQ9IjQ0IiByeD0iMTMiIGZpbGw9IiNGMkFCNjIiLz48cGF0aCBkPSJNMzMgNTFMMjEgNjdIMjlMMjcgNzdMMzkgNjFIMzFaIiBmaWxsPSIjRkZGMUUwIiBzdHJva2U9IiNGRkYxRTAiIHN0cm9rZS13aWR0aD0iMyIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIvPjxyZWN0IHg9Ijc4IiB5PSIxMiIgd2lkdGg9IjQyIiBoZWlnaHQ9IjM4IiByeD0iMTIiIGZpbGw9IiM4RTg3RTAiLz48cmVjdCB4PSI4OSIgeT0iMjcuNSIgd2lkdGg9IjIwIiBoZWlnaHQ9IjciIHJ4PSIzLjUiIGZpbGw9IiNFQUU2RkMiLz48cmVjdCB4PSI3OCIgeT0iNzgiIHdpZHRoPSI0MiIgaGVpZ2h0PSIzOCIgcng9IjEyIiBmaWxsPSIjOEU4N0UwIi8+PHJlY3QgeD0iODkiIHk9IjkzLjUiIHdpZHRoPSIyMCIgaGVpZ2h0PSI3IiByeD0iMy41IiBmaWxsPSIjRUFFNkZDIi8+PC9zdmc+',
)]
class BloxentRules extends Extension
{
    private const string PATH = 'extensions/Others/BloxentRules/database/migrations';

    public function getConfig($values = []): array
    {
        return [
            ['name' => 'most', 'type' => 'number', 'label' => 'How often one rule may work in an hour', 'default' => 500, 'min_value' => 1, 'max_value' => 100000, 'required' => false, 'description' => 'What is more waits for the next hour. Nothing is lost.'],
            ['name' => 'inside', 'type' => 'checkbox', 'label' => 'Messages may go to addresses in your own network, and without https', 'default' => false, 'required' => false, 'description' => 'Only turn this on when the other program runs beside your shop. Whoever may write rules can then reach what is behind your firewall.'],
        ];
    }

    public function boot(): void
    {
        foreach ([Rule::class, Run::class, Post::class] as $one) {
            Gate::policy($one, RulesPolicy::class);
        }
        Gate::policy(Grace::class, GracePolicy::class);
        Patience::listen();
        Event::listen('permissions', fn (): array => ['admin.bxrules.view' => 'View rules and what they did', 'admin.bxrules.update' => 'Write rules and turn them on']);
        Runner::$most = max(1, (int) ($this->config('most') ?: 500));
        Web::$inside = (bool) $this->config('inside');
        Runner::listen();
        Event::listen('bxguard.forget', function (User $user): void {
            Post::where('user_id', $user->id)->delete();
            Run::where('user_id', $user->id)->update(['said' => null, 'user_id' => null]);
        });
        if (app()->runningInConsole()) {
            Schedule::call(fn () => Runner::clock())->name('bxrules')->everyMinute()->withoutOverlapping(10)->onOneServer();
            Schedule::call(fn () => Runner::tidy())->name('bxrules-tidy')->dailyAt('04:10')->onOneServer();
        }
    }

    public function installed(): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function upgraded($old = null): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function uninstalled(): void
    {
        ExtensionHelper::rollbackMigrations(self::PATH);
    }
}
