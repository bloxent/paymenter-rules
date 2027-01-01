# Rules for Paymenter

When this happens, and if that is so, then do these things. Without a line of code. By Bloxent, part of Zrzur.

<!-- cover -->
![Rules for Paymenter: when this happens, do that](art/cover.png)
<!-- /cover -->

- **When:** a bill is new, due soon, late or paid. An order. A service is turned on or off, ends, or is some days old. Somebody wants to leave. A ticket is new, answered, closed, or nobody has answered it for some days. A new account.
- **If:** amount, product, category, department, words in a ticket, country, how many bills somebody has paid, and more. After a wait, if you like: *a new bill, one day later, still open*.
- **Then:** write to the customer or to your team, sort a ticket or answer in it, give credit, keep the services on for some days, try the payment again, put a late charge on the bill, or tell another program.
- **And again:** a late bill or an old service can start the same rule every so many days, as often as you say.
- **Days of grace for each product:** a game server is turned off after three days, a website after ten, the large one is kept for sixty. For a product or a whole category, and everything else keeps the days of your shop.
- **Try it** shows what a rule would do with the newest thing that fits, and does nothing.
- **Once for each thing.** A rule never writes twice about the same bill, and what a rule does wakes no other rule.
- **It says what it did,** and why it left something out.
- Ten examples to begin with. They come turned off.

<!-- pictures -->
## In pictures

### When this happens, do that

Rules in plain words. Begin with an example and change it.

![The list of rules](art/page.webp)

### Make a rule

What starts it, when it counts, what is done.

![The form for a new rule](art/new.webp)

### Days of grace

Each product and each category has as much time as you give it.

![The list of products and categories with their days](art/grace.webp)

### What they did

Every run with its result, also those that were left out.

![The list of runs](art/done.webp)

<!-- /pictures -->

## Put it in

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install rules` on the command line. By hand:
<!-- /way -->

1. Unpack the file into `extensions/Others/BloxentRules`.
2. Turn on **BloxentRules** in the admin menu under *Extensions*.
3. Open *Rules* and begin with an example.

Tried with Paymenter 1.6.3. It needs the cron job of Paymenter, which your shop has already.

## Messages to other programs

A message is a `POST` with JSON:

```json
{ "id": "…", "event": "bill_paid", "at": "2027-01-05T10:00:00Z", "data": { "id": 7, "number": "INV-7", "amount": 12.5, "currency": "EUR", "customer": { "id": 3 } } }
```

`Bloxent-Signature` is `t=<seconds>,v1=<HMAC-SHA256 of "t.body" with your key>`. Look at it before you believe a message, and refuse old ones:

```php
preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $_SERVER['HTTP_BLOXENT_SIGNATURE'] ?? '', $is);
$good = $is && abs(time() - $is[1]) < 300 && hash_equals(hash_hmac('sha256', "$is[1].$body", $key), $is[2]);
```

If the other side is silent or says something other than 2xx, it is tried again after 1, 5, 30 minutes, 2 and 12 hours, always with the same `id`. The answer 410 ends it at once.

## Money and late bills

- **Try the payment again** uses the credit of the customer first, if there is enough and your shop uses credit by itself, then the card or account they have saved. Never twice in twelve hours, never while a payment is on its way, and never in the first twelve hours of a bill, because Paymenter has only just tried then.
- **A late charge** is a part of what is open, a fixed sum, or both, and never more than the limit you set for all charges of a bill together. It becomes a debit note, so the bill stays as it was written. Void the note in Paymenter, and the charge is gone. What you may ask for, and whether a letter has to come first, depends on your country.
- **Days of grace:** longer times hold the clock of Paymenter back, shorter ones come first. Before a server is deleted it is off for two days at least. The page says how many services would be turned off right away by a smaller number. Only members of the team who may change services can set them.

In letters, `{open}` is what is still to pay, `{due}` the day it was due, and `{off}` the day the server is turned off.

## Good to know

- Name, e-mail and texts of customers only go to another program if you turn that on in the rule.
- Messages go to https addresses outside your network only. There is a setting for programs that run beside your shop.
- Keys are sealed in the database. Only members of the team who may write rules see them.
- A rule that gives credit can only be made by somebody who may change credit.
- Customers can turn letters from rules off in their account. For news and offers many countries want a yes first: our Letters extension asks for it.
- A rule cannot turn a server off or end it. Only the days of grace do that.
- Messages are kept for 30 days, what a rule did for 90.

## What was tried

198 checks run in a real Paymenter 1.6.3. Among them are 95 pretended days with its real cron job, in which four products were turned off and deleted each on its own day. The new try of a payment ran against a pretended gateway, not with a real card.

## Test it

`tests/run.sh <container>` runs all checks in a local Paymenter and undoes everything. Never on a shop with customers.
