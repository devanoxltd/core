<?php

declare(strict_types=1);

namespace Devanox\Core\Contracts\Enums;

use BackedEnum;

/**
 * TODO: add doc the use of this interface in the app
 */
interface Module
{
    public function label(): string;

    /**
     * @return array<string, list<BackedEnum>>|list<string>
     */
    public function permissions(): array;

    public function isDefault(): bool;

    public function isCentralOnly(): bool;

    public function parent(): ?self;
}
