<?php
/** A middleware receives the request and the next handler and returns a Response. */

declare(strict_types=1);

interface Middleware
{
    public function handle(Request $req, callable $next): Response;
}
