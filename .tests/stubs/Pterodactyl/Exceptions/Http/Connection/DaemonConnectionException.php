<?php

namespace Pterodactyl\Exceptions\Http\Connection;

use GuzzleHttp\Exception\GuzzleException;

/**
 * Test stub of the panel's DaemonConnectionException, which wraps the Guzzle error from a Wings call. The panel's
 * message is generic and ends with a request ID; the Guzzle error is kept as the previous exception.
 */
class DaemonConnectionException extends \Exception
{
    public function __construct(GuzzleException $previous, bool $useStatusCode = true)
    {
        parent::__construct('There was an error while attempting to communicate with the daemon. (request id: test)', 0, $previous);
    }
}
