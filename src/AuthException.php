<?php
namespace RecordToko;
/**
 * Discogs refused the token (HTTP 401 or 403): revoked, regenerated,
 * mistyped, or not allowed for this resource. The code is the HTTP status.
 */
class AuthException extends \RuntimeException {}
