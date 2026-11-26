<?php

declare(strict_types=1);

namespace Filevora\Model;

/**
 * The authenticated caller. Public methods still take the documented $ctx
 * array; this object is built from it once and checked.
 */
final readonly class Principal
{
    public function __construct(
        public string $id,
        public string $tenantId,
    ) {
    }

    /** @param array<string, mixed> $ctx */
    public static function fromContext(array $ctx): self
    {
        $principal = $ctx['principal'] ?? null;
        if (!is_array($principal) || !isset($principal['id'], $principal['tenantId']) || !is_string($principal['id']) || !is_string($principal['tenantId']) || $principal['tenantId'] === '') {
            throw \Filevora\fail('UNAUTHORIZED');
        }

        return new self($principal['id'], $principal['tenantId']);
    }

    /** @return array{id:string,tenantId:string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'tenantId' => $this->tenantId];
    }
}
