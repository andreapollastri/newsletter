import { afterEach, describe, expect, it, vi } from 'vitest';
import { signalAcceptedPasskeys, signalRemovedPasskey } from '@/lib/passkey-signals';

const account = { rp_id: 'news.example.com', user_id: 'dXNlcg', name: 'ada@example.com', display_name: 'Ada' };

describe('passkey signals', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('tells the device which passkey was removed', async () => {
        const signalUnknownCredential = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('PublicKeyCredential', { signalUnknownCredential });

        await signalRemovedPasskey('news.example.com', 'Y3JlZA');

        expect(signalUnknownCredential).toHaveBeenCalledWith({ rpId: 'news.example.com', credentialId: 'Y3JlZA' });
    });

    it('sends the passkeys the account accepts, and the name only while there is one', async () => {
        const signalAllAcceptedCredentials = vi.fn().mockResolvedValue(undefined);
        const signalCurrentUserDetails = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('PublicKeyCredential', { signalAllAcceptedCredentials, signalCurrentUserDetails });

        await signalAcceptedPasskeys(account, ['Y3JlZA']);
        expect(signalAllAcceptedCredentials).toHaveBeenCalledWith({ rpId: 'news.example.com', userId: 'dXNlcg', allAcceptedCredentialIds: ['Y3JlZA'] });
        expect(signalCurrentUserDetails).toHaveBeenCalledWith({ rpId: 'news.example.com', userId: 'dXNlcg', name: 'ada@example.com', displayName: 'Ada' });

        await signalAcceptedPasskeys(account, []);
        expect(signalAllAcceptedCredentials).toHaveBeenLastCalledWith({ rpId: 'news.example.com', userId: 'dXNlcg', allAcceptedCredentialIds: [] });
        expect(signalCurrentUserDetails).toHaveBeenCalledTimes(1);
    });

    it('does nothing where the browser has no Signal API, and never throws', async () => {
        vi.stubGlobal('PublicKeyCredential', undefined);
        await expect(signalRemovedPasskey('news.example.com', 'Y3JlZA')).resolves.toBeUndefined();

        vi.stubGlobal('PublicKeyCredential', { signalUnknownCredential: vi.fn().mockRejectedValue(new DOMException('', 'SecurityError')) });
        await expect(signalRemovedPasskey('news.example.com', 'Y3JlZA')).resolves.toBeUndefined();
    });
});
