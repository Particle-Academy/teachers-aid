<?php

declare(strict_types=1);

namespace ParticleAcademy\TeachersAid\Agent;

use ParticleAcademy\TeachersAid\Plan\ChangePlan;

/** What one turn produced: a reply or unfinished notice, and proposals to review. */
final class TurnResult
{
    public function __construct(
        public readonly string $reply,
        public readonly ChangePlan $plan,
        public readonly int $steps = 0,
        public readonly bool $hitStepLimit = false,
        public readonly bool $completed = true,
        public readonly ?string $finishReason = null,
    ) {
    }

    public function hasProposals(): bool
    {
        return ! $this->plan->isEmpty();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [
            'reply'          => $this->reply,
            'plan'           => $this->plan->toArray(),
            'steps'          => $this->steps,
            'hit_step_limit' => $this->hitStepLimit,
        ];

        // Drivers that predate finish metadata keep their exact wire shape.
        if ($this->finishReason !== null) {
            $result['completed'] = $this->completed;
            $result['finish_reason'] = $this->finishReason;
        }

        return $result;
    }
}
