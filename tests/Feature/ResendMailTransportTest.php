<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Illuminate\Mail\Message;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\Mail;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Resend\Client;
use Resend\Transporters\HttpTransporter;
use Resend\ValueObjects\ApiKey;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;

use function Pest\Laravel\mock;

it('sends mail through the configured Resend transport', function (): void {
    config([
        'mail.default' => 'resend',
        'mail.from' => ['address' => 'sender@example.test', 'name' => 'Instituta'],
        'services.resend.key' => 're_test_key',
    ]);

    $mailer = Mail::mailer();
    expect($mailer->getSymfonyTransport())->toBeInstanceOf(ResendTransport::class);

    $httpClient = mock(ClientInterface::class);
    $httpClient->shouldReceive('sendRequest')->once()
        ->withArgs(function (RequestInterface $request): bool {
            expect($request->getMethod())->toBe('POST')
                ->and((string) $request->getUri())->toBe('https://api.resend.com/emails')
                ->and($request->getHeaderLine('Authorization'))->toBe('Bearer re_test_key')
                ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))
                ->toMatchArray([
                    'from' => '"Instituta" <sender@example.test>',
                    'to' => ['recipient@example.test'],
                    'subject' => 'Transport test',
                    'text' => 'A test message',
                ]);

            return true;
        })
        ->andReturn(new Response(200, ['Content-Type' => 'application/json'], '{"id":"resend-test-message"}'));

    // The SDK creates its own HTTP client, so replace it at the transport boundary.
    $transporter = new HttpTransporter(
        $httpClient,
        BaseUri::from('api.resend.com'),
        Headers::withAuthorization(ApiKey::from('re_test_key')),
    );
    $mailer->setSymfonyTransport(new ResendTransport(new Client($transporter)));

    $sent = $mailer->raw('A test message', function (Message $message): void {
        $message->to('recipient@example.test')->subject('Transport test');
    });

    expect($sent->getMessageId())->toBe('resend-test-message');
});
