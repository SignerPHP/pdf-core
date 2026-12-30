<?php

declare(strict_types=1);

namespace SignerPHP\PdfCore\Revision;

/**
 * What differs between two revisions of the same file.
 *
 * Objects inside object streams are compared one by one. The streams the file really uses as
 * cross-reference sections or object streams are containers, not content: they are listed in
 * $containers, not as changes. A stream that only declares /Type /XRef or /ObjStm is content.
 * A page may still point at a real container, so a validator should check that none is drawn.
 * Objects written again with identical content are listed in $identicalRewrites.
 *
 * $trailerChanges names the trailer entries that lead to the content (/Root, /Info, /Encrypt)
 * and now have another value. A save can replace the whole document by pointing /Root at a
 * catalog that was already in the file, with no object changed.
 */
final readonly class RevisionChanges
{
    /**
     * @param  list<ObjectChange>  $changes  ordered by object number
     * @param  list<int>  $identicalRewrites
     * @param  list<string>  $trailerChanges  trailer keys, without the slash
     * @param  list<int>  $containers  object numbers of the containers written or replaced
     */
    public function __construct(
        public int $fromRevision,
        public int $toRevision,
        public array $changes,
        public array $identicalRewrites = [],
        public array $trailerChanges = [],
        public array $containers = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->changes === [] && $this->trailerChanges === [];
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
