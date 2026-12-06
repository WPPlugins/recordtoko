<?php
namespace RecordToko;

/**
 * Optional for a ProductStore (0.7.1): lets the Notes line in a product
 * description follow the listing's notes on Discogs (see NotesLine).
 *
 * The store keeps the notes text RecordToko last adopted for a product
 * (as typed, see NotesText). A product created by an import gets it at
 * creation; an older product has none yet, and the reconcile then only
 * records the current notes, without touching the description.
 */
interface NotesStore {
    /** The notes RecordToko last adopted for the product; null when it has none yet. */
    public function adoptedNotes( int $id ): ?string;

    /** Records the notes as adopted. Plain bookkeeping: no product save, nothing pushed. */
    public function storeNotes( int $id, string $notes ): void;

    /** The product description as stored. */
    public function productDescription( int $id ): string;

    /**
     * Writes a new product description. Never pushes anything to Discogs:
     * RecordToko's own product saves are muted for the order listener.
     */
    public function storeDescription( int $id, string $description ): void;
}
