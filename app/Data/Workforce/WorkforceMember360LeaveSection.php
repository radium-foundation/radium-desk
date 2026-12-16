<?php

namespace App\Data\Workforce;

readonly class WorkforceMember360LeaveSection
{
    /**
     * @param  list<WorkforceMember360LeaveItem>  $upcoming
     * @param  list<WorkforceMember360LeaveItem>  $history
     * @param  list<array{date: string, category: string, text: string, informed: string}>  $autoLeaveExplanations
     */
    public function __construct(
        public bool $balanceAvailable,
        public string $balanceNote,
        public array $upcoming,
        public array $history,
        public array $autoLeaveExplanations = [],
        public ?string $repeatAbsenceLabel = null,
    ) {}
}
