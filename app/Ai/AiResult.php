<?php

namespace App\Ai;

use App\Models\AiRun;

/** What came back from one AI call, with the run that recorded it. */
final class AiResult
{
    public function __construct(
        public readonly AiRun $run,
        public readonly ?string $content,
    ) {}

    public function ok(): bool
    {
        return $this->run->status === 'succeeded' && $this->content !== null;
    }
}
