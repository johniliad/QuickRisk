<?php

declare(strict_types=1);

/**
 * Deterministic calculation-progress reporter.
 *
 * Progress is measured in declared work units with a fixed total of 100. The denominator is known
 * before sensitivity execution starts, so every emitted percentage is monotonic and reproducible for
 * a given payload. The units are a transparent computational-progress model, not a wall-clock ETA.
 */
final class QkProgressReporter
{
    /** @var callable */
    private $emitter;

    private float $completed = 0.0;

    private float $lastEmitted = -1.0;

    /** @param callable(array<string,mixed>):void $emitter */
    public function __construct(callable $emitter)
    {
        $this->emitter = $emitter;
    }

    public function add(float $units, string $stage, string $message = ''): void
    {
        if (!is_finite($units) || $units < 0.0) {
            return;
        }
        $this->completed = min(100.0, $this->completed + $units);
        $percent = $this->completed;
        // Emit at most twice per percent except at the exact end. The calculation itself remains
        // deterministic; throttling only controls network/event volume.
        if ($percent < 100.0 && $percent - $this->lastEmitted < 0.5) {
            return;
        }
        $this->lastEmitted = $percent;
        ($this->emitter)([
            'type' => 'progress',
            'progress' => round($percent, 2),
            'completedUnits' => round($this->completed, 4),
            'totalUnits' => 100,
            'unitBasis' => 'deterministic-weighted-calculation-work-units',
            'stage' => $stage,
            'message' => $message,
        ]);
    }

    public function complete(string $stage = 'finalising', string $message = 'Calculation complete'): void
    {
        $remaining = 100.0 - $this->completed;
        if ($remaining > 0.0) {
            $this->add($remaining, $stage, $message);
        } elseif ($this->lastEmitted < 100.0) {
            $this->add(0.5, $stage, $message);
        }
    }
}
