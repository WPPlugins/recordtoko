<?php
namespace RecordToko;

/**
 * Optional for a ProductStore (0.8.0): lets the media and sleeve condition of
 * a linked product follow its listing on Discogs, in the record details and
 * in the text an import wrote (see GradeLine). The reconcile decides what to
 * follow; the store only reads and writes.
 */
interface GradesStore extends DescriptionStore {
    /**
     * The grades the product holds now, trimmed ('' = none).
     *
     * @return array{condition:string,sleeve_condition:string}
     */
    public function productGrades( int $id ): array;

    /** Writes the grades as plain meta, an empty one left as it is. No product save, nothing pushed. */
    public function storeGrades( int $id, string $condition, string $sleeve ): void;

    /** The short description as stored. */
    public function productShortDescription( int $id ): string;

    /** Writes a new short description, nothing else. Never pushes anything to Discogs. */
    public function storeShortDescription( int $id, string $short ): void;
}
