<?php

namespace Leaf\Billing\Paddle;

/**
 * A Paddle customer, shaped for Leaf Billing's Customer class
 */
class Customer
{
    public $id;
    public $name;
    public $email;
    public $phone = null;
    public $address = null;
    public $description = null;
    public $metadata;
    public $data;

    public function __construct(array $customer)
    {
        $this->id = (string) ($customer['id'] ?? '');
        $this->name = $customer['name'] ?? null;
        $this->email = $customer['email'] ?? null;
        $this->metadata = is_array($customer['custom_data'] ?? null) ? $customer['custom_data'] : [];
        $this->data = $customer;
    }
}
