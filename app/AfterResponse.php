<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Contracts\Foundation\Application;

/**
 * Runs work after the HTTP response has been sent, in the same PHP process.
 *
 * The panel's public/index.php calls $response->send(), which ends the request for the web server
 * (fastcgi_finish_request() under PHP-FPM), and then $kernel->terminate(), which runs the application's terminating
 * callbacks. nginx's read timeout therefore no longer applies to the work. No queue and no worker are involved.
 */
class AfterResponse
{
    public function __construct(private Application $app)
    {
    }

    public function run(\Closure $work): void
    {
        $this->app->terminating($work);
    }
}
