<?php

namespace App\Services\Customers;

use App\Models\Customer;
use Illuminate\Support\Collection;

class CustomerWriteResult
{
    /**
     * @param  Collection<int, array{customer: Customer, score: int, reasons: list<string>}>  $matches
     */
    public function __construct(
        public ?Customer $customer,
        public Collection $matches,
        public bool $needsConfirmation,
    ) {}
}
