<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Paymenter\Extensions\Others\BloxentRules\Models\Post;
use Paymenter\Extensions\Others\BloxentRules\Models\Run;

/** At once, and not only when the clock comes by. */
class Go implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // What is left over is found by the clock.
    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $what, public int $id) {}

    public function handle(): void
    {
        if ($this->what === 'run') {
            ($one = Run::find($this->id)) && Runner::run($one);
        } else {
            ($one = Post::find($this->id)) && Web::send($one);
        }
    }
}
