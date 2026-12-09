<?php
namespace RecordToko;

/**
 * A store that knows which products an import saved as a draft because
 * their listing was not For Sale, and can publish them again (0.7.6).
 *
 * Only an import set a product's publish status, so a record imported while
 * its listing was a Draft (or Expired) stayed hidden in the shop after the
 * seller put the listing up for sale on Discogs: the reconcile gave it stock,
 * but nothing published it until a full re-import. The reconcile now
 * publishes such a product when it reads the listing For Sale and the
 * product holds stock — what a re-import would do. A draft the seller made
 * by hand is never touched.
 *
 * Optional, like DiscogsPriceStore: a store without it keeps the behaviour
 * from before 0.7.6.
 */
interface ImportDraftStore {
    /** The product is a draft because an import found its listing not For Sale. */
    public function isImportDraft( int $id ): bool;

    /** Publishes such a product and forgets that the import drafted it. Nothing is pushed to Discogs. */
    public function publishImportDraft( int $id ): void;
}
