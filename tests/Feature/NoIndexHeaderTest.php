<?php

namespace Tests\Feature;

use App\Http\Middleware\AddNoIndexHeader;
use Tests\TestCase;

class NoIndexHeaderTest extends TestCase
{
    public function test_web_responses_include_noindex_robots_header(): void
    {
        $response = $this->get('/login-redirect');

        $response->assertHeader('X-Robots-Tag', AddNoIndexHeader::HEADER_VALUE);
    }

    public function test_iclock_endpoints_skip_noindex_robots_header(): void
    {
        $response = $this->get('/iclock/cdata');

        $response->assertHeaderMissing('X-Robots-Tag');
    }
}
