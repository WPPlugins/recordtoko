<?php
namespace RecordToko;

/**
 * Optional next to RecordDetailsStore (0.7.1): tells, without writing
 * anything, how many details fillRecordDetails() would add. The reconcile
 * fills details in portions and uses this to skip products that have them
 * all and to count the products still to do.
 */
interface RecordDetailsCheck {
    /**
     * @param array{release_id?:int,condition?:string,sleeve_condition?:string,catno?:string} $details
     * @return int how many of $details the product misses (0 = nothing to add)
     */
    public function missingRecordDetails( int $id, array $details ): int;
}
