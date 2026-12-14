<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Support;

use Facades\Igniter\System\Helpers\MailHelper;
use Igniter\Storefront\Support\VendorSignup;

it('leaves the registration emails to the multivendor manager when it sends them', function(): void {
    $vendor = new class
    {
        public int $id = 7;
    };
    $manager = new class
    {
        public ?object $sentFor = null;

        public function sendRegistrationEmails(object $vendor): void
        {
            $this->sentFor = $vendor;
        }
    };
    MailHelper::shouldReceive('queueTemplate')->never();

    VendorSignup::sendRegistrationEmails($manager, $vendor);

    expect($manager->sentFor)->toBe($vendor);
});

it('sends the registration emails with the variables their templates use', function(): void {
    setting()->set(['site_email' => 'site@example.test', 'site_name' => 'Example']);
    $vendor = new class
    {
        public int $id = 7;

        public string $owner_email = 'owner@example.test';

        public string $owner_name = 'Ada Owner';

        public function mailGetData(): array
        {
            return [
                'vendor' => $this,
                'vendor_owner_name' => $this->owner_name,
                'vendor_requires_approval' => true,
                'admin_login_url' => 'https://example.test/admin/login',
            ];
        }
    };
    $expected = [
        'vendor_owner_name' => 'Ada Owner',
        'vendor_requires_approval' => true,
        'admin_login_url' => 'https://example.test/admin/login',
    ];

    MailHelper::shouldReceive('queueTemplate')->once()->withArgs(fn(string $template, array $data, array $to): bool => $template === 'igniterlabs.multivendor::mail.registration'
        && array_intersect_key($data, $expected) === $expected
        && $to === ['owner@example.test', 'Ada Owner']);
    MailHelper::shouldReceive('queueTemplate')->once()->withArgs(fn(string $template, array $data, array $to): bool => $template === 'igniterlabs.multivendor::mail.registration_alert'
        && array_intersect_key($data, $expected) === $expected
        && str_ends_with((string)$data['vendor_approval_link'], 'igniterlabs/multivendor/vendors/edit/7')
        && $to === ['site@example.test', 'Example']);

    VendorSignup::sendRegistrationEmails(new class {}, $vendor);
});
