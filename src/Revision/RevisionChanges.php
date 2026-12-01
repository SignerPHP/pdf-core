<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Revision;

/**
 * Objects that differ between two revisions of the same file. Cross-reference streams and
 * object streams are containers, not content, and are left out; objects inside object
 * streams are compared one by one. Objects written again with identical content are
 * listed in $identicalRewrites, not as changes.
 */
final readonly class RevisionChanges
{
    /**
     * @param  list<ObjectChange>  $changes  ordered by object number
     * @param  list<int>  $identicalRewrites
     */
    public function __construct(
        public int $fromRevision,
        public int $toRevision,
        public array $changes,
        public array $identicalRewrites = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    public function change(int $oid): ?ObjectChange
    {
        foreach ($this->changes as $change) {
            if ($change->oid === $oid) {
                return $change;
            }
        }

        return null;
    }

    /**
     * @return list<ObjectChange>
     */
    public function ofKind(ObjectChangeKind $kind): array
    {
        return array_values(array_filter(
            $this->changes,
            static fn (ObjectChange $change): bool => $change->kind === $kind,
        ));
    }
}
