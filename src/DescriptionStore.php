<?php
namespace RecordToko;

/**
 * Optional for a ProductStore: the product description, read and written
 * (0.8.0, out of NotesStore). Shared by the Notes line (NotesStore) and the
 * media and sleeve condition (GradesStore).
 */
interface DescriptionStore {
    /** The product description as stored. */
    public function productDescription( int $id ): string;

    /**
     * Writes a new product description. Never pushes anything to Discogs:
     * RecordToko's own product saves are muted for the order listener.
     */
    public function storeDescription( int $id, string $description ): void;
}
