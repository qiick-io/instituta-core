import { csrfHeaders } from '@/lib/identity-confirmation';
import { current } from '@/routes/phones';

type PhoneSubscription = { endpoint: string; p256dh: string; auth: string };

export type PhoneSupport = 'supported' | 'needs-home-screen' | 'unsupported';

/** On iPhone and iPad, only a web app on the Home Screen has push. iPadOS calls itself a Mac. */
export function phoneSupport(): PhoneSupport {
    if (
        'serviceWorker' in navigator &&
        'PushManager' in window &&
        'Notification' in window
    ) {
        return 'supported';
    }

    return /iPhone|iPad|iPod/.test(navigator.userAgent) ||
        (navigator.userAgent.includes('Macintosh') &&
            navigator.maxTouchPoints > 1)
        ? 'needs-home-screen'
        : 'unsupported';
}

function keyBytes(publicKey: string): Uint8Array<ArrayBuffer> {
    const binary = atob(publicKey.replaceAll('-', '+').replaceAll('_', '/'));

    return Uint8Array.from(binary, (character) => character.charCodeAt(0));
}

/** Call it from a tap: browsers ask for the permission only then. Null when the person refuses. */
export async function subscribePhone(
    publicKey: string,
): Promise<PhoneSubscription | null> {
    if ((await Notification.requestPermission()) !== 'granted') {
        return null;
    }

    await navigator.serviceWorker.register('/sw.js');
    const { pushManager } = await navigator.serviceWorker.ready;
    // An older subscription can belong to a replaced instance key.
    await (await pushManager.getSubscription())?.unsubscribe();
    const subscription = await pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: keyBytes(publicKey),
    });
    const { keys } = subscription.toJSON();

    return {
        endpoint: subscription.endpoint,
        p256dh: keys?.p256dh ?? '',
        auth: keys?.auth ?? '',
    };
}

/** Removes the subscription and the service worker from this browser. */
export async function forgetPhone(): Promise<void> {
    const registration = await navigator.serviceWorker?.getRegistration('/');
    await (await registration?.pushManager?.getSubscription())?.unsubscribe();
    await registration?.unregister();
}

/**
 * Whether this browser was registered and the server no longer knows it for the signed-in person.
 * It then forgets the subscription, so the person is told once. It never registers again by itself:
 * that needs a new identity confirmation.
 */
export async function hasLostRegistration(): Promise<boolean> {
    const registration = await navigator.serviceWorker?.getRegistration('/');

    if (!registration) {
        return false;
    }

    const subscription = await registration.pushManager?.getSubscription();

    if (subscription) {
        const response = await fetch(current.url(), {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...csrfHeaders(),
            },
            body: JSON.stringify({ endpoint: subscription.endpoint }),
        });

        // An error says nothing about the subscription.
        if (
            !response.ok ||
            ((await response.json()) as { is_registered: boolean })
                .is_registered
        ) {
            return false;
        }
    }

    await forgetPhone();

    return true;
}
