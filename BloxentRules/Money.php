<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use App\Enums\AdjustmentNoteStatus;
use App\Enums\AdjustmentNoteType;
use App\Enums\InvoiceTransactionStatus;
use App\Helpers\ExtensionHelper;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Others\BloxentRules\Models\Rule;
use Throwable;

/** The two things a rule can do with an open bill that move money. */
class Money
{
    /** Two rules on one day are still one try. */
    private const int REST = 43200;

    private static function open(mixed $bill): Invoice
    {
        $bill = $bill instanceof Invoice ? $bill->fresh() : null;
        $bill || throw new Refused('There is no bill here.');
        $bill->status === Invoice::STATUS_PENDING && $bill->remaining > 0 || throw new Refused('The bill is not open any more.');
        $bill->transactions->contains(fn ($one): bool => $one->status === InvoiceTransactionStatus::Processing) && throw new Refused('A payment for this bill is on its way already.');

        return $bill;
    }

    /** Takes the money once more the way the customer has agreed to. */
    public static function again(mixed $bill, bool $really): string
    {
        $bill = self::open($bill);
        $rest = $bill->remaining;
        if (config('settings.credits_enabled') && config('settings.credits_auto_use', true) && Credit::where(['user_id' => $bill->user_id, 'currency_code' => $bill->currency_code])->where('amount', '>=', $rest)->exists()) {
            $really && DB::transaction(function () use ($bill): void {
                User::whereKey($bill->user_id)->lockForUpdate()->first();
                $bill = self::open($bill);
                $have = Credit::where(['user_id' => $bill->user_id, 'currency_code' => $bill->currency_code])->lockForUpdate()->first();
                $have && $have->amount >= $bill->remaining || throw new Refused('The credit was used meanwhile.');
                $much = $bill->remaining;
                $have->update(['amount' => round((float) $have->amount - $much, 2)]);
                ExtensionHelper::addPayment($bill->id, null, amount: $much, isCreditTransaction: true);
            });

            return "Bill $bill->id is paid with the credit of the customer";
        }
        $way = collect(Facts::services($bill))->filter(fn (Service $one): bool => $one->user_id === $bill->user_id)->map(fn (Service $one) => $one->billingAgreement)->first(fn ($one): bool => $one && $one->user_id === $bill->user_id && $one->gateway) ?? throw new Refused('This customer has saved no way to pay for it.');
        if ($really) {
            // Paymenter tries a new bill itself, and the answer of a bank can take its time.
            $bill->created_at?->gt(now()->subSeconds(self::REST)) && throw new Refused('The bill is not twelve hours old. Paymenter itself has only just tried it.');
            Cache::add("bxrules:again:$bill->id", 1, self::REST) || throw new Refused('It was tried already in the last twelve hours.');
            try {
                $took = ExtensionHelper::charge($way->gateway, $bill, $way);
            } catch (Throwable $e) {
                throw new Refused("The payment with $way->name did not work: ".mb_substr(strip_tags($e->getMessage()), 0, 160));
            }
            $took || throw new Refused("The payment with $way->name was not accepted.");
        }

        return number_format($rest, 2)." $bill->currency_code from $way->name for bill $bill->id";
    }

    /** A charge for being late: a debit note of its own. The bill itself stays as it was written. */
    public static function late(Rule $rule, array $then, mixed $bill, string $why, bool $really): string
    {
        $bill = self::open($bill);
        $items = (float) $bill->items->sum(fn ($one): float => $one->price * $one->quantity);
        $plus = round((float) ($then['amount'] ?? 0), 2);
        ! $plus || ($then['currency'] ?? '') === $bill->currency_code || throw new Refused("This bill is in $bill->currency_code, the charge in ".($then['currency'] ?? '?').'.');
        $much = $plus + min($items, $bill->remaining) * max(0, (float) ($then['part'] ?? 0)) / 100;
        // All charges of all rules together, without those that somebody has taken back.
        $had = (float) $bill->adjustmentNotes()->where('status', AdjustmentNoteStatus::Active->value)->whereIn('id', DB::table('ext_bloxent_rules_fees')->where('invoice_id', $bill->id)->select('note_id'))->sum('amount');
        $much = round(min($much, $items * min(100, max(0, (float) ($then['top'] ?? 10))) / 100 - $had), 2);
        $much >= 0.01 || throw new Refused('This bill has as much on top as you allow.');
        $really && DB::transaction(function () use ($rule, $bill, $much, $why): void {
            $note = $bill->adjustmentNotes()->create(['type' => AdjustmentNoteType::Debit->value, 'amount' => $much, 'description' => mb_substr($why, 0, 250) ?: 'Late charge']);
            DB::table('ext_bloxent_rules_fees')->insert(['rule_id' => $rule->id, 'invoice_id' => $bill->id, 'note_id' => $note->id, 'created_at' => now(), 'updated_at' => now()]);
        });

        return number_format($much, 2)." $bill->currency_code more on bill $bill->id";
    }
}
