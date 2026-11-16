<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_home_page_sends_guests_to_the_login_screen(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }
}
