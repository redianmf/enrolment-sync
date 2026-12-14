<?php

declare(strict_types=1);

namespace App\Import\Row;

use App\Import\Classify\Reason;

final readonly class ValidationOutcome
{
    private function __construct(
        public ?EnrolmentRow $row,
        public ?Reason $reason,
        public string $detail,
        public ?string $warning,
    ) {
    }

    public static function accepted(EnrolmentRow $row, ?string $warning = null): self
    {
        return new self($row, null, '', $warning);
    }

    public static function rejected(Reason $reason, string $detail): self
    {
        return new self(null, $reason, $detail, null);
    }

    public function isAccepted(): bool
    {
        return $this->row !== null;
    }
}
