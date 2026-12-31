<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Paymenter\Extensions\Others\BloxentRules\Models\Post;
use Paymenter\Extensions\Others\BloxentRules\Models\Rule;
use Throwable;

/** Messages to other programs. Signed, tried again when the other side is silent, and never into your own network. */
class Web
{
    /** Minutes until the next try. */
    public const array AGAIN = [1, 5, 30, 120, 720];

    /** Set by the owner when the other program runs in the same house. */
    public static bool $inside = false;

    public static function put(?Rule $rule, string $url, string $secret, string $event, array $data, ?int $user = null): Post
    {
        $id = (string) Str::uuid();

        return Post::create(['rule_id' => $rule?->id, 'user_id' => $user, 'uuid' => $id, 'url' => $url, 'secret' => $secret, 'next_at' => now(), 'body' => json_encode(['id' => $id, 'event' => $event, 'at' => now()->toIso8601ZuluString(), 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    /** One IP address this may be sent to, or null. */
    public static function address(string $url): ?string
    {
        $parts = parse_url($url);
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        if ($host === '' || isset($parts['user']) || ! in_array($parts['scheme'] ?? '', self::$inside ? ['https', 'http'] : ['https'], true)) {
            return null;
        }
        $all = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(gethostbynamel($host) ?: [], array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
        // One that is inside is enough to refuse: a name may answer with another one next time.
        foreach ($all as $ip) {
            if (! self::$inside && ! self::open($ip)) {
                return null;
            }
        }

        return $all[0] ?? null;
    }

    public static function open(string $ip): bool
    {
        // Old addresses can hide in new ones, and some networks of providers are not on the list of PHP.
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) && ! \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, ['100.64.0.0/10', '192.0.0.0/24', '192.88.99.0/24', '198.18.0.0/15', '224.0.0.0/4', '::ffff:0:0/96', '64:ff9b::/96', '2002::/16', '2001::/32', 'fc00::/7', 'fe80::/10', 'ff00::/8']);
    }

    public static function sign(string $secret, int $time, string $body): string
    {
        return "t=$time,v1=".hash_hmac('sha256', "$time.$body", $secret);
    }

    public static function send(Post $post): void
    {
        // Two workers never send the same one.
        if (! Post::whereKey($post->id)->where('state', 'waiting')->where('next_at', '<=', now())->update(['state' => 'sending', 'updated_at' => now()])) {
            return;
        }
        // As it is in the table now: what was changed there would otherwise not be written back.
        $post->refresh();
        $code = $error = null;
        try {
            $ip = self::address($post->url);
            if (! $ip) {
                $post->update(['state' => 'failed', 'tries' => $post->tries + 1, 'code' => null, 'error' => 'This address is not reachable from outside, or has no https.']);

                return;
            }
            $host = trim((string) parse_url($post->url, PHP_URL_HOST), '[]');
            $port = parse_url($post->url, PHP_URL_PORT) ?: (str_starts_with($post->url, 'https') ? 443 : 80);
            $code = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->withUserAgent('Bloxent-Rules/1.0')
                ->withHeaders(['Bloxent-Id' => $post->uuid, 'Bloxent-Signature' => self::sign($post->secret, now()->timestamp, $post->body)])
                // The address that was looked at is the one that is used. What comes back is not kept, however much it is.
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["$host:$port:".(str_contains($ip, ':') ? "[$ip]" : $ip)]], 'sink' => '/dev/null'])
                ->withBody($post->body, 'application/json')->post($post->url)->status();
        } catch (ConnectionException) {
            $error = 'Nobody answered.';
        } catch (Throwable $e) {
            report($e);
            $error = 'It could not be sent.';
        }
        $good = $code >= 200 && $code < 300;
        $wait = self::AGAIN[$post->tries] ?? null;
        // Gone means gone.
        $over = $good || $code === 410 || $wait === null;
        $post->update(['state' => $good ? 'done' : ($over ? 'failed' : 'waiting'), 'tries' => $post->tries + 1, 'code' => $code, 'error' => $good ? null : ($error ?? "The other side said $code."), 'next_at' => $over ? now() : now()->addMinutes($wait)]);
    }
}
