<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use App\Events;
use App\Helpers\NotificationHelper;
use App\Mail\Mail as Letter;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\NotificationTemplate;
use App\Models\Order;
use App\Models\Service;
use App\Models\ServiceCancellation;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Paymenter\Extensions\Others\BloxentRules\Models\Post;
use Paymenter\Extensions\Others\BloxentRules\Models\Rule;
use Paymenter\Extensions\Others\BloxentRules\Models\Run;
use Throwable;

/** Sees what happens, and does what the rules say. Every rule does its work once for each thing. */
class Runner
{
    public const array THENS = ['letter' => 'Write to the customer', 'team' => 'Write to your team', 'post' => 'Tell another program', 'ticket' => 'Sort the ticket', 'answer' => 'Answer in the ticket', 'credit' => 'Give credit', 'hold' => 'Do not turn the services off for some days', 'again' => 'Try the payment again', 'late' => 'Put a late charge on the bill'];

    /** So many in one hour from one rule. More of them wait. */
    public static int $most = 500;

    /** What a rule does wakes no other rule: two could wake each other for ever. */
    private static bool $busy = false;

    public static function listen(): void
    {
        // None of these may answer false: Laravel would then tell nobody else, not even Paymenter itself.
        $turned = fn (Model $one, string $to): bool => $one->wasChanged('status') && $one->status === $to;
        Event::listen(Events\Invoice\Finalized::class, fn ($e) => $e->invoice->status === Invoice::STATUS_PENDING ? self::saw('bill_new', $e->invoice) : null);
        Event::listen(Events\Invoice\Paid::class, fn ($e) => self::saw('bill_paid', $e->invoice));
        Event::listen(Events\Order\Finalized::class, fn ($e) => self::saw('order_new', $e->order));
        Event::listen(Events\Service\Created::class, fn ($e) => $e->service->status === Service::STATUS_ACTIVE ? self::saw('service_on', $e->service) : null);
        Event::listen(Events\Service\Updated::class, function ($e) use ($turned): void {
            foreach (['service_on' => Service::STATUS_ACTIVE, 'service_off' => Service::STATUS_SUSPENDED, 'service_over' => Service::STATUS_CANCELLED] as $event => $to) {
                // Turned off and on again is a new time. The same minute is not.
                $turned($e->service, $to) && self::saw($event, $e->service, $event === 'service_over' ? '' : ':'.now()->format('YmdHi'));
            }
        });
        Event::listen(Events\ServiceCancellation\Created::class, fn ($e) => self::saw('leave', $e->cancellation));
        Event::listen(Events\Ticket\Updated::class, fn ($e) => $turned($e->ticket, 'closed') ? self::saw('ticket_closed', $e->ticket, ':'.now()->format('YmdHi')) : null);
        Event::listen(Events\TicketMessage\Created::class, function ($e): void {
            $one = $e->ticketMessage;
            $own = $one->user_id === $one->ticket?->user_id;
            // Paymenter makes the ticket first and its text after it. A rule that looks for words needs both.
            if ($one->ticket && ! TicketMessage::where('ticket_id', $one->ticket_id)->where('id', '<', $one->id)->exists()) {
                self::saw('ticket_new', $one->ticket);

                return;
            }
            self::saw($own ? 'ticket_customer' : 'ticket_team', $one);
        });
        Event::listen(Events\User\Created::class, fn ($e) => self::saw('user_new', $e->user));
    }

    private static function saw(string $event, Model $one, string $more = ''): void
    {
        if (self::$busy) {
            return;
        }
        // A rule that breaks never stops an order or a payment, and it writes only once those are safely kept.
        DB::afterCommit(function () use ($event, $one, $more): void {
            try {
                foreach (Rule::where(['event' => $event, 'is_active' => true])->get(['id', 'wait']) as $rule) {
                    self::plan($rule, $one, $more);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private static function plan(Rule $rule, Model $one, string $more = ''): void
    {
        $due = now()->addMinutes($rule->wait);
        $run = Run::firstOrCreate(['rule_id' => $rule->id, 'mark' => $one->getKey().$more], ['subject' => $one->getKey(), 'user_id' => Facts::user($one)?->id, 'due_at' => $due]);
        if ($run->wasRecentlyCreated && ! $rule->wait) {
            Go::dispatch('run', $run->id)->afterCommit();
        }
    }

    /** Once a minute. */
    public static function clock(): void
    {
        foreach (Rule::where('is_active', true)->whereIn('event', Facts::DAYS)->get() as $rule) {
            try {
                self::look($rule);
            } catch (Throwable $e) {
                report($e);
            }
        }
        try {
            Patience::clock();
        } catch (Throwable $e) {
            report($e);
        }
        // Something ended in the middle. Better one time too few than twice.
        Run::where('state', 'running')->where('updated_at', '<', now()->subMinutes(15))->update(['state' => 'failed', 'said' => json_encode(['It was not finished.'])]);
        Post::where('state', 'sending')->where('updated_at', '<', now()->subMinutes(15))->update(['state' => 'waiting']);
        $end = now()->addSeconds(45);
        foreach (Run::where('state', 'waiting')->where('due_at', '<=', now())->orderBy('due_at')->limit(300)->get() as $run) {
            if (now()->gt($end)) {
                return;
            }
            self::run($run);
        }
        foreach (Post::where('state', 'waiting')->where('next_at', '<=', now())->orderBy('next_at')->limit(100)->get() as $post) {
            if (now()->gt($end)) {
                return;
            }
            Web::send($post);
        }
    }

    private static function look(Rule $rule): void
    {
        // What became true while the shop was off is still found for three days, but nothing from before the rule.
        $from = now()->subDays(3)->max($rule->since);
        // The first time, and after that every so many days.
        for ($turn = 0; $turn < ($rule->every ? min(100, max(1, $rule->times)) : 1); $turn++) {
            self::turn($rule, $from, $rule->days + $turn * $rule->every, $turn);
        }
    }

    private static function turn(Rule $rule, CarbonInterface $from, int $days, int $turn): void
    {
        $between = fn ($query, string $column, int $shift) => $query->whereBetween($column, [$from->copy()->addDays($shift), now()->addDays($shift)]);
        $some = match ($rule->event) {
            // Paymenter knows only the day. A bill is late when its day is over.
            'bill_late' => $between(Invoice::where('status', Invoice::STATUS_PENDING), 'due_at', -$days - 1),
            'bill_soon' => $between(Invoice::where('status', Invoice::STATUS_PENDING), 'due_at', $days),
            'service_age' => $between(Service::where('status', Service::STATUS_ACTIVE), 'created_at', -$days),
            'ticket_silent' => $between(Ticket::where('status', 'open'), 'updated_at', -$days),
        };
        $some->limit(1000)->get()->each(fn (Model $one) => self::plan($rule, $one, $rule->event === 'ticket_silent' ? ':'.$one->updated_at->timestamp : ($turn ? ':'.($turn + 1) : '')));
    }

    public static function run(Run $run): void
    {
        $rule = $run->rule;
        if (! $rule || $run->due_at->isFuture()) {
            return;
        }
        if ($rule->is_active && Run::where(['rule_id' => $rule->id, 'state' => 'done'])->where('updated_at', '>', now()->subHour())->count() >= self::$most) {
            return;
        }
        if (! Run::whereKey($run->id)->where('state', 'waiting')->update(['state' => 'running', 'updated_at' => now()])) {
            return;
        }
        $end = fn (string $state, array $said) => $run->update(['state' => $state, 'said' => $said]);
        if (! $rule->is_active) {
            $end('left', ['The rule was turned off.']);

            return;
        }
        $one = Facts::find($rule->event, $run->subject);
        if (! $one) {
            $end('left', ['It is not there any more.']);

            return;
        }
        if (! Facts::fit($rule->ifs ?? [], $rule->all, Facts::of($one))) {
            $end('left', ['The conditions did not hold.']);

            return;
        }
        $said = [];
        $bad = false;
        self::$busy = true;
        try {
            foreach ($rule->thens as $then) {
                // One that does not work does not stop the others. And what one has changed, the next one knows.
                $one = $one->fresh() ?? $one;
                try {
                    $said[] = self::act($rule, $then, $one, true);
                } catch (Refused $why) {
                    $bad = true;
                    $said[] = $why->getMessage();
                } catch (Throwable $e) {
                    report($e);
                    $bad = true;
                    $said[] = (self::THENS[$then['do'] ?? ''] ?? 'Something').': this did not work. The log of Paymenter says why.';
                }
            }
        } finally {
            self::$busy = false;
        }
        $end($bad ? 'failed' : 'done', $said);
    }

    /** What would happen now, with the newest thing that fits. Nothing is done. @return array{about: ?string, fits: bool, said: list<string>} */
    public static function dry(Rule $rule): array
    {
        $class = Facts::EVENTS[$rule->event];
        $some = $class::query()->latest('id')
            ->when($rule->event === 'bill_paid', fn ($query) => $query->where('status', Invoice::STATUS_PAID))
            ->when(in_array($rule->event, ['bill_new', 'bill_soon', 'bill_late'], true), fn ($query) => $query->where('status', Invoice::STATUS_PENDING))
            ->limit(100)->get()->filter(fn (Model $one): bool => (bool) Facts::user($one));
        $one = $some->first(fn (Model $one): bool => Facts::fit($rule->ifs ?? [], $rule->all, Facts::of($one)));
        $about = $one ?? $some->first();
        if (! $about) {
            return ['about' => null, 'fits' => false, 'said' => []];
        }
        $said = $one ? array_map(function (array $then) use ($rule, $one): string {
            try {
                return self::act($rule, $then, $one, false);
            } catch (Refused $why) {
                return $why->getMessage();
            }
        }, $rule->thens) : [];

        return ['about' => class_basename($about).' '.Facts::of($about)['number'].', '.Facts::user($about)->name, 'fits' => (bool) $one, 'said' => $said];
    }

    /** Does one thing and says so. With $really = false it only says so. */
    private static function act(Rule $rule, array $then, Model $one, bool $really): string
    {
        $user = Facts::user($one) ?? throw new Refused('There is no customer any more.');
        $facts = Facts::of($one);
        $ticket = Facts::ticket($one);
        $title = fn (): string => mb_substr(Facts::fill((string) ($then['title'] ?? ''), $one, $facts, true), 0, 200);
        $inside = fn (): string => preg_replace('/\n\s*\n/', "\n", Str::markdown(Facts::fill((string) ($then['text'] ?? ''), $one, $facts), ['html_input' => 'escape', 'allow_unsafe_links' => false]));

        switch ($then['do'] ?? '') {
            case 'letter':
                $really && NotificationHelper::sendNotification('bxrules_letter', ['title' => $title(), 'inside' => $inside()], $user);

                return "A letter to $user->email: {$title()}";

            case 'team':
                $to = array_values(array_filter(array_map(trim(...), explode(',', (string) ($then['to'] ?? ''))), fn (string $each): bool => (bool) filter_var($each, FILTER_VALIDATE_EMAIL)));
                $to || throw new Refused('Nobody of your team is named.');
                foreach ($really ? $to : [] as $each) {
                    Mail::to($each)->queue(new Letter(NotificationTemplate::where('key', 'bxrules_letter')->firstOrFail(), ['title' => $title(), 'inside' => $inside()]));
                }

                return 'A letter to '.implode(', ', $to).": {$title()}";

            case 'post':
                $url = (string) ($then['url'] ?? '');
                if ($really) {
                    $data = ($then['who'] ?? false) ? $facts + ['customer' => ['id' => $user->id, 'first_name' => $user->first_name, 'last_name' => $user->last_name]] : array_diff_key($facts, ['email' => 1, 'text' => 1, 'subject' => 1]) + ['customer' => ['id' => $user->id]];
                    $post = Web::put($rule, $url, (string) ($then['secret'] ?? ''), $rule->event, $data, $user->id);
                    Go::dispatch('post', $post->id)->afterCommit();
                }

                return 'A signed message to '.parse_url($url, PHP_URL_HOST);

            case 'ticket':
                $ticket || throw new Refused('There is no ticket here.');
                $set = array_filter(['priority' => $then['priority'] ?? null, 'department' => $then['department'] ?? null, 'assigned_to' => $then['member'] ?? null, 'status' => $then['status'] ?? null]);
                if (isset($set['assigned_to']) && ! User::whereKey($set['assigned_to'])->whereNotNull('role_id')->exists()) {
                    throw new Refused('This person is not in your team any more.');
                }
                $really && $ticket->update($set);

                return "Ticket $ticket->id: ".implode(', ', array_map(fn (string $key, mixed $value): string => str_replace('_', ' ', $key).' '.($key === 'assigned_to' ? User::find($value)->name : $value), array_keys($set), $set));

            case 'answer':
                $ticket || throw new Refused('There is no ticket here.');
                $member = User::whereKey($then['member'] ?? 0)->whereNotNull('role_id')->first() ?? throw new Refused('This person is not in your team any more.');
                $really && $ticket->messages()->create(['user_id' => $member->id, 'message' => Facts::fill((string) ($then['text'] ?? ''), $one, $facts)]);

                return "An answer in ticket $ticket->id in the name of $member->name";

            case 'credit':
                config('settings.credits_enabled') || throw new Refused('Credit is turned off in the settings of Paymenter.');
                $much = round((float) ($then['amount'] ?? 0), 2);
                $much > 0 || throw new Refused('The credit has no amount.');
                $really && DB::transaction(function () use ($user, $then, $much): void {
                    User::whereKey($user->id)->lockForUpdate()->first();
                    $have = Credit::firstOrCreate(['user_id' => $user->id, 'currency_code' => $then['currency']], ['amount' => 0]);
                    $have->update(['amount' => round((float) $have->amount + $much, 2)]);
                });

                return number_format($much, 2)." $then[currency] credit for $user->email";

            case 'hold':
                $days = max(1, min(30, (int) ($then['days'] ?? 1)));
                $some = array_filter(Facts::services($one), fn (Service $each): bool => $each->status === Service::STATUS_ACTIVE && $each->user_id === $user->id);
                foreach ($really ? $some : [] as $each) {
                    // Never shorter than somebody else has promised.
                    ! $each->suspend_hold_until || $each->suspend_hold_until->lt(today()->addDays($days)) ? $each->update(['suspend_hold_until' => today()->addDays($days)]) : null;
                }

                return count($some)." services stay on for $days more days";

            case 'again':
                return Money::again($one, $really);

            case 'late':
                return Money::late($rule, $then, $one, $title(), $really);
        }
        throw new Refused('This rule wants something unknown.');
    }

    /** Old notes are not kept. The mark of a run stays, or it would happen again. */
    public static function tidy(): void
    {
        Post::whereIn('state', ['done', 'failed'])->where('updated_at', '<', now()->subDays(30))->delete();
        Run::whereNotIn('state', ['waiting', 'running'])->where('updated_at', '<', now()->subDays(90))->whereNotNull('said')->update(['said' => null]);
    }
}
