<?php
namespace RecordToko;
/**
 * Discogs gave no clear answer to a write that cannot safely be sent twice
 * (a 5xx, or no answer within the timeout): it may have gone through anyway.
 */
class UnconfirmedWriteException extends \RuntimeException {}
