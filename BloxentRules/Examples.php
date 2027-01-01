<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use App\Models\Currency;

/** Rules to begin with. They come turned off. */
class Examples
{
    public const array NAMES = ['welcome' => 'Say hello when the first server is on', 'friendly' => 'A friendly letter when a bill is three days late', 'urgent' => 'Tickets with "down" or "offline" come first', 'waiting' => 'Tell the team when a ticket waits for two days', 'large' => 'Tell the team about a large order', 'year' => 'A thank you with credit after one year', 'leaving' => 'Ask what went wrong when somebody leaves', 'again' => 'Try a payment three more times, every two days', 'charge' => 'A late charge of 2 % each week, 10 % at most', 'last' => 'Say on which day the server is turned off'];

    /** @return array<string, mixed> */
    public static function get(string $which, string $mail): array
    {
        $letter = fn (string $title, string $text): array => ['do' => 'letter', 'title' => $title, 'text' => $text];
        $team = fn (string $title, string $text): array => ['do' => 'team', 'to' => $mail, 'title' => $title, 'text' => $text];
        $if = fn (string $what, string $how, string $value): array => ['what' => $what, 'how' => $how, 'value' => $value];

        return [...['name' => self::NAMES[$which], 'is_active' => false, 'all' => true, 'days' => 0, 'wait' => 0], ...match ($which) {
            'welcome' => ['event' => 'service_on', 'wait' => 60, 'ifs' => [$if('services', 'most', '1')], 'thens' => [$letter('Is everything running, {first_name}?', "Hello {first_name},\n\n{product} has been on for an hour. If something is not as you want it, just answer in a ticket.\n\n[Open it]({link})")]],
            'friendly' => ['event' => 'bill_late', 'days' => 3, 'ifs' => [], 'thens' => [$letter('Bill {number} is still open', "Hello {first_name},\n\nperhaps it was forgotten: {amount} is still open.\n\n[Open the bill]({link})")]],
            'urgent' => ['event' => 'ticket_new', 'all' => false, 'ifs' => [$if('subject', 'has', 'down, offline'), $if('text', 'has', 'down, offline')], 'thens' => [['do' => 'ticket', 'priority' => 'high'], $team('Urgent: {subject}', "{first_name} writes about {product}.\n\n[Open the ticket]({link})")]],
            'waiting' => ['event' => 'ticket_silent', 'days' => 2, 'ifs' => [], 'thens' => [$team('Ticket {number} waits', "{first_name} has been waiting for two days: {subject}\n\n[Open the ticket]({link})")]],
            'large' => ['event' => 'order_new', 'ifs' => [$if('amount', 'least', '100')], 'thens' => [$team('A large order: {amount}', '{first_name} {last_name} ordered {product}.')]],
            'year' => ['event' => 'service_age', 'days' => 365, 'ifs' => [], 'thens' => [['do' => 'credit', 'amount' => 5, 'currency' => config('settings.default_currency') ?: Currency::first()?->code], $letter('One year with us', "Hello {first_name},\n\n{product} is one year old today. Thank you. There is a little credit in your account.")]],
            'leaving' => ['event' => 'leave', 'ifs' => [], 'thens' => [$letter('What could we do better?', "Hello {first_name},\n\nyou have cancelled {product}. If you tell us in one sentence what was missing, we will read it.")]],
            'again' => ['event' => 'bill_late', 'days' => 0, 'every' => 2, 'times' => 3, 'ifs' => [], 'thens' => [['do' => 'again']]],
            'charge' => ['event' => 'bill_late', 'days' => 7, 'every' => 7, 'times' => 5, 'ifs' => [], 'thens' => [['do' => 'late', 'part' => 2, 'amount' => 0, 'currency' => config('settings.default_currency') ?: Currency::first()?->code, 'top' => 10, 'title' => 'Late charge for bill {number}'], $letter('There is a late charge on bill {number}', "Hello {first_name},\n\nbill {number} was due on {due} and is still open. With the late charge it is now {open}.\n\n[Pay it]({link})")]],
            'last' => ['event' => 'bill_late', 'days' => 1, 'ifs' => [$if('services', 'least', '1')], 'thens' => [$letter('{product} will be turned off on {off}', "Hello {first_name},\n\n{open} for {product} is still open. Without a payment we turn it off on {off}. Your files stay for some time after that.\n\n[Pay it]({link})")]],
        }];
    }
}
