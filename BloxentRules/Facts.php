<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use App\Classes\Price;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\ServiceCancellation;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** What a rule may know about the thing it is about. Always as it is now, not as it was. */
class Facts
{
    /** event => what it is about */
    public const array EVENTS = [
        'bill_new' => Invoice::class, 'bill_soon' => Invoice::class, 'bill_late' => Invoice::class, 'bill_paid' => Invoice::class,
        'order_new' => Order::class,
        'service_on' => Service::class, 'service_off' => Service::class, 'service_over' => Service::class, 'service_age' => Service::class, 'leave' => ServiceCancellation::class,
        'ticket_new' => Ticket::class, 'ticket_customer' => TicketMessage::class, 'ticket_team' => TicketMessage::class, 'ticket_silent' => Ticket::class, 'ticket_closed' => Ticket::class,
        'user_new' => User::class,
    ];

    public const array NAMES = [
        'bill_new' => 'A new bill', 'bill_soon' => 'A bill is due in some days', 'bill_late' => 'A bill is late by some days', 'bill_paid' => 'A bill is paid',
        'order_new' => 'A new order',
        'service_on' => 'A service is turned on', 'service_off' => 'A service is turned off', 'service_over' => 'A service has ended', 'service_age' => 'A service is some days old', 'leave' => 'Somebody wants to leave',
        'ticket_new' => 'A new ticket', 'ticket_customer' => 'The customer answers in a ticket', 'ticket_team' => 'Your team answers in a ticket', 'ticket_silent' => 'Nobody has answered a ticket for some days', 'ticket_closed' => 'A ticket is closed',
        'user_new' => 'Somebody makes an account',
    ];

    /** Those that need a number of days. */
    public const array DAYS = ['bill_soon', 'bill_late', 'service_age', 'ticket_silent'];

    public const array FIELDS = [
        'status' => 'State of the bill, service or ticket', 'amount' => 'Amount', 'currency' => 'Money', 'product' => 'Product', 'category' => 'Category', 'department' => 'Department', 'priority' => 'Priority', 'subject' => 'Subject of the ticket', 'text' => 'Text, or why they leave', 'country' => 'Country of the customer', 'email' => 'E-mail of the customer', 'paid_bills' => 'Bills this customer has paid', 'services' => 'Services this customer has running', 'days' => 'Days since the customer made an account',
    ];

    /** Which of them a text may name. */
    public const array PLACES = ['first_name', 'last_name', 'shop', 'number', 'amount', 'product', 'subject', 'link', 'open', 'due', 'off'];

    /** Those that can come back every so many days. */
    public const array AGAIN = ['bill_late', 'service_age'];

    public static function find(string $event, int $id): ?Model
    {
        return isset(self::EVENTS[$event]) ? (self::EVENTS[$event])::find($id) : null;
    }

    public static function user(Model $one): ?User
    {
        return match (true) {
            $one instanceof User => $one,
            $one instanceof ServiceCancellation => $one->service?->user,
            $one instanceof TicketMessage => $one->ticket?->user,
            default => $one->user,
        };
    }

    public static function ticket(Model $one): ?Ticket
    {
        return $one instanceof Ticket ? $one : ($one instanceof TicketMessage ? $one->ticket : null);
    }

    /** @return list<Service> */
    public static function services(Model $one): array
    {
        return array_values(array_filter(match (true) {
            $one instanceof Service => [$one],
            $one instanceof ServiceCancellation => [$one->service],
            $one instanceof Order => $one->services->all(),
            $one instanceof Invoice => $one->items->filter(fn ($item): bool => $item->reference_type === Service::class)->map(fn ($item) => $item->reference)->all(),
            (bool) self::ticket($one) => [self::ticket($one)->service],
            default => [],
        }));
    }

    /** @return array<string, mixed> */
    public static function of(Model $one): array
    {
        $user = self::user($one);
        $ticket = self::ticket($one);
        $products = collect(self::services($one))->map->product->filter()->unique('id');
        [$amount, $currency] = match (true) {
            $one instanceof Invoice => [(float) $one->total, $one->currency_code],
            $one instanceof Order => [(float) $one->services->sum(fn (Service $each): float => $each->price * $each->quantity), $one->currency_code],
            $one instanceof Service => [(float) $one->price * $one->quantity, $one->currency_code],
            $one instanceof ServiceCancellation => [(float) $one->service?->price, $one->service?->currency_code],
            default => [null, null],
        };

        return [
            'id' => $one instanceof TicketMessage ? $one->ticket_id : ($one instanceof ServiceCancellation ? $one->service_id : $one->getKey()),
            'number' => $one instanceof Invoice ? (string) ($one->number ?: $one->id) : (string) ($ticket->id ?? $one->getKey()),
            'status' => $ticket->status ?? ($one instanceof ServiceCancellation ? $one->service?->status : $one->getAttribute('status')),
            'amount' => $amount, 'currency' => $currency,
            'product' => $products->pluck('name')->values()->all(), 'category' => $products->map(fn ($each) => $each->category?->name)->filter()->unique()->values()->all(),
            'department' => $ticket?->department, 'priority' => $ticket?->priority, 'subject' => $ticket?->subject,
            'text' => match (true) {
                $one instanceof TicketMessage => (string) $one->message,
                $one instanceof Ticket => (string) $one->messages()->oldest('id')->value('message'),
                $one instanceof ServiceCancellation => (string) $one->reason,
                default => null,
            },
            'country' => $user?->properties->firstWhere('key', 'country')?->value,
            'email' => $user?->email,
            'paid_bills' => $user ? Invoice::where(['user_id' => $user->id, 'status' => Invoice::STATUS_PAID])->count() : 0,
            'services' => $user ? Service::where(['user_id' => $user->id, 'status' => Service::STATUS_ACTIVE])->count() : 0,
            'days' => $user ? (int) $user->created_at->diffInDays(now()) : 0,
        ];
    }

    /** Whether the conditions of a rule hold. */
    public static function fit(array $ifs, bool $all, array $facts): bool
    {
        if (! $ifs) {
            return true;
        }
        $found = array_map(fn (array $one): bool => self::holds($facts[$one['what'] ?? ''] ?? null, (string) ($one['how'] ?? ''), trim((string) ($one['value'] ?? ''))), $ifs);

        return $all ? ! in_array(false, $found, true) : in_array(true, $found, true);
    }

    private static function holds(mixed $is, string $how, string $value): bool
    {
        if (in_array($how, ['least', 'most'], true)) {
            $value = str_replace(',', '.', $value);

            return is_numeric($is) && is_numeric($value) && ($how === 'least' ? $is >= (float) $value : $is <= (float) $value);
        }
        // Several values with commas between them: one is enough.
        $values = array_filter(array_map(fn (string $one): string => mb_strtolower(trim($one)), explode(',', $value)), fn (string $one): bool => $one !== '');
        $texts = array_map(fn (mixed $one): string => mb_strtolower(trim((string) (is_float($one) ? round($one, 2) : $one))), (array) $is);
        $same = array_intersect($texts, $values) !== [];
        $in = array_filter($texts, fn (string $text): bool => array_filter($values, fn (string $one): bool => str_contains($text, $one)) !== []) !== [];

        return match ($how) {
            'is' => $same,
            'not' => ! $same,
            'has' => $in,
            'hasnt' => ! $in,
            default => false,
        };
    }

    /** The values a text may name. They come from people: nothing in them is a link, a picture or a heading. */
    public static function fill(string $text, Model $one, array $facts, bool $plain = false): string
    {
        $user = self::user($one);
        $price = fn (?float $much): string => $much === null ? '' : (string) (new Price(['price' => $much, 'currency' => Currency::find($facts['currency']) ?? Currency::first()]))->formatted->price;
        $ticket = self::ticket($one);
        $service = self::services($one)[0] ?? null;
        $with = [
            'first_name' => $user?->first_name, 'last_name' => $user?->last_name, 'shop' => config('app.name'), 'number' => $facts['number'], 'amount' => $price($facts['amount']), 'product' => implode(', ', $facts['product']), 'subject' => $facts['subject'],
            'link' => match (true) {
                (bool) $ticket => route('tickets.show', $ticket),
                $one instanceof Invoice => route('invoices.show', $one),
                (bool) $service => route('services.show', $service),
                default => route('home'),
            },
            'open' => $price($one instanceof Invoice ? (float) $one->remaining : $facts['amount']),
            'due' => ($one instanceof Invoice ? $one->due_at : $service?->expires_at)?->locale(app()->getLocale())->isoFormat('LL'),
            'off' => $service ? Patience::day($service)?->locale(app()->getLocale())->isoFormat('LL') : null,
        ];

        return preg_replace_callback('/\{('.implode('|', self::PLACES).')\}/', fn (array $is): string => $is[1] === 'link' || $plain ? preg_replace('/\s+/u', ' ', (string) $with[$is[1]]) : self::quiet((string) $with[$is[1]]), $text);
    }

    private static function quiet(string $said): string
    {
        // Every sign Markdown knows gets a stroke before it. "://" and "www." would become links by themselves.
        $said = preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~:&"@\/])/', '\\\\$1', preg_replace('/\s+/u', ' ', $said));

        return $said;
    }
}
