<?php
namespace RecordToko;

/**
 * Optional for a ProductStore: fills in the record details a product misses
 * (media and sleeve condition, catalogue number, release id). Products
 * imported before 0.7.0 often lack them; Fair/Shop Scan shows them on its
 * confirm card and the customer QR uses the release id. Only missing values
 * are added: a value already there, perhaps typed by hand, is never touched
 * here. A media or sleeve condition changed on Discogs is followed by the
 * reconcile through GradesStore (0.8.0).
 */
interface RecordDetailsStore {
    /**
     * @param array{release_id?:int,condition?:string,sleeve_condition?:string,catno?:string} $details
     * @return int how many details were added (0 = the product had them all)
     */
    public function fillRecordDetails( int $id, array $details ): int;
}
