<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Data\WebPushSubscriptionData;
use App\Models\WebPushSubscription;
use App\Services\WebPush\PushServiceClientService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the push subscription a browser created: its address decides where the server sends requests. */
final class StorePhoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'endpoint' => ['bail', 'required', 'string', 'max:2048', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || PushServiceClientService::allowedHost($value) === null) {
                    $fail(__('This browser uses a push service that Instituta does not support.'));
                }
            }],
            // An uncompressed P-256 point (65 bytes) and a 16-byte secret, both base64url.
            'p256dh' => ['required', 'string', 'regex:/\AB[A-Za-z0-9_-]{86}\z/'],
            'auth' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{22}\z/'],
            'label' => ['required', 'string', 'max:'.WebPushSubscription::MAX_LABEL_LENGTH, 'not_regex:/[\p{C}\p{Zl}\p{Zp}]/u'],
        ];
    }

    public function subscription(): WebPushSubscriptionData
    {
        return new WebPushSubscriptionData(
            endpoint: $this->string('endpoint')->toString(),
            p256dh: $this->string('p256dh')->toString(),
            auth: $this->string('auth')->toString(),
            label: $this->string('label')->toString(),
        );
    }
}
