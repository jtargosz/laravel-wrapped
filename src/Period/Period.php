<?php

namespace Jtargosz\Wrapped\Period;

use DateTimeImmutable;

/**
 * A range of calendar days, both ends included.
 *
 * Days have no timezone on purpose: a commit belongs to the period by the
 * date its author saw on their own clock, so a commit made at 23:30 on
 * 31 December in Warsaw counts for that year everywhere.
 */
final class Period
{
    /**
     * @param  int|null  $year  set when the period is one calendar year, whole or to date
     */
    public function __construct(
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $to,
        public readonly ?int $year = null,
        public readonly bool $capped = false,
    ) {}

    public function fromDate(): string
    {
        return $this->from->format('Y-m-d');
    }

    public function toDate(): string
    {
        return $this->to->format('Y-m-d');
    }

    /**
     * True when $date (Y-m-d) is inside the period.
     */
    public function contains(string $date): bool
    {
        return $date >= $this->fromDate() && $date <= $this->toDate();
    }

    /**
     * A year that has not ended yet.
     */
    public function isYearToDate(): bool
    {
        return $this->year !== null && $this->to->format('m-d') !== '12-31';
    }

    /**
     * The snapshot file name. A year keeps one file while it grows day by
     * day; the snapshot itself knows the HEAD it was built from.
     */
    public function key(): string
    {
        return $this->year !== null ? (string) $this->year : $this->fromDate().'_'.$this->toDate();
    }

    public function days(): int
    {
        return (int) $this->from->diff($this->to)->days + 1;
    }

    /**
     * "2026", "2026 so far" or "3 Mar 2026 – 30 Jun 2026".
     */
    public function label(): string
    {
        if ($this->year === null) {
            return $this->rangeLabel();
        }

        return $this->isYearToDate() ? $this->year.' so far' : (string) $this->year;
    }

    /**
     * "1 Jan – 15 Dec 2026" or "3 Mar 2025 – 30 Jun 2026".
     */
    public function rangeLabel(): string
    {
        if ($this->from->format('Y') === $this->to->format('Y')) {
            return $this->from->format('j M').' – '.$this->to->format('j M Y');
        }

        return $this->from->format('j M Y').' – '.$this->to->format('j M Y');
    }

    /**
     * @return array{from: string, to: string, year: int|null, key: string, label: string}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->fromDate(),
            'to' => $this->toDate(),
            'year' => $this->year,
            'key' => $this->key(),
            'label' => $this->label(),
        ];
    }
}
