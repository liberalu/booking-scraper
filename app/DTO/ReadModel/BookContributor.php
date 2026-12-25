<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class BookContributor
{
    public function __construct(
        public string $name,
        public string $role,
    ) {
    }

    /**
     * @return array{name: string, role: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'role' => $this->role,
        ];
    }
}
