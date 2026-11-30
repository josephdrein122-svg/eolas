<?php

namespace Tests\Unit;

use App\Models\Customer;
use Tests\TestCase;

class CustomerInitialsTest extends TestCase
{
    public function test_a_title_is_left_out_of_a_persons_initials(): void
    {
        $customer = new Customer([
            'title' => 'Mr',
            'first_name' => 'Joe',
            'middle_name' => 'Michael',
            'last_name' => 'Drein',
            'display_name' => 'Mr Joe Michael Drein',
        ]);

        $this->assertSame('JD', $customer->initials());
    }

    public function test_an_organisation_uses_the_first_two_name_words(): void
    {
        $customer = new Customer([
            'display_name' => 'Riviera Insurance',
            'organisation_name' => 'Riviera Insurance',
        ]);

        $this->assertSame('RI', $customer->initials());
    }
}
