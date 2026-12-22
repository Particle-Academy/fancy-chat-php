<?php

declare(strict_types=1);

namespace FancyChat\Tests\Support;

use Closure;
use FancyChat\StagedWrite;

/** Count real host callback invocations, with an optional controlled interleave. */
final class SurvivorWrite implements StagedWrite
{
    public int $previews = 0;
    public int $writes = 0;
    public ?Closure $onPreview = null;
    public ?Closure $onApply = null;

    public function preview(array $proposal): array
    {
        $this->previews++;
        if ($this->onPreview !== null) {
            ($this->onPreview)();
        }
        return [];
    }

    public function apply(array $approval, string $decision, mixed $edited = null): array
    {
        $this->writes++;
        if ($this->onApply !== null) {
            ($this->onApply)();
        }
        return ['ok' => true];
    }
}
