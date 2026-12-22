<?php

namespace App\Services\Navigation;

/**
 * Ein Glied im Brotkrumen-Pfad: Bezeichnung und Ziel. Die aktuelle Seite hat kein Ziel.
 */
final readonly class Breadcrumb
{
    public function __construct(
        public string $label,
        public ?string $url = null,
    ) {}

    public function asCurrent(): self
    {
        return new self($this->label);
    }
}
