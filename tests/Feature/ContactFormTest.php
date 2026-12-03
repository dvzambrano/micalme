<?php

namespace Tests\Feature;

use App\Http\ContactProtection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ContactFormTest extends TestCase
{
    public function test_contact_requires_turnstile_and_sends_only_to_the_configured_mailbox(): void
    {
        config([
            'services.contact.email' => 'support@example.test',
            'services.turnstile.secret' => 'test-secret',
            'mail.default' => 'array',
            'mail.from.address' => 'sender@example.test',
        ]);
        Http::fake([ContactProtection::VERIFY_URL => Http::response([
            'success' => true,
            'hostname' => 'localhost',
            'action' => 'contact',
        ])]);

        $contact = [
            'name' => 'Ana',
            'email' => 'ana@example.test',
            'subject' => 'Consulta',
            'message' => 'Necesito ayuda con mi cuenta.',
            'to' => 'third-party@example.test',
        ];

        $this->post(route('contact.send'), $contact)->assertOk()->assertSee('verificación');
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());

        $this->post(route('contact.send'), $contact + ['cf-turnstile-response' => 'valid-token'])
            ->assertOk()->assertContent('OK');

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $mail = $messages->first()->getOriginalMessage();
        $this->assertCount(1, $mail->getTo());
        $this->assertSame('support@example.test', $mail->getTo()[0]->getAddress());
        $this->assertSame([], $mail->getReplyTo());
    }
}
