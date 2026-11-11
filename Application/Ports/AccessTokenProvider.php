<?php

declare(strict_types=1);

namespace Plugins\Import\Application\Ports;

interface AccessTokenProvider
{
    /** A bearer token. Never logged, never echoed, never put in an exception message. */
    public function token(): string;

    /** Drop a cached token (the server said it is no longer valid). */
    public function forget(): void;
}
