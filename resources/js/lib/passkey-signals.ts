/**
 * The WebAuthn Signal API: tells the password manager of the device (iCloud Keychain, Google Password
 * Manager…) which passkeys of this account still work, so that a passkey removed here stops being
 * offered on the device too. Chrome and Edge 132+, Safari 26+; elsewhere nothing happens.
 */

export interface PasskeyAccount {
    rp_id: string;
    user_id: string;
    name: string;
    display_name: string;
}

interface SignalApi {
    signalUnknownCredential?: (options: { rpId: string; credentialId: string }) => Promise<void>;
    signalAllAcceptedCredentials?: (options: { rpId: string; userId: string; allAcceptedCredentialIds: string[] }) => Promise<void>;
    signalCurrentUserDetails?: (options: { rpId: string; userId: string; name: string; displayName: string }) => Promise<void>;
}

function signals(): SignalApi | null {
    const api = (globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential;

    return api ? (api as SignalApi) : null;
}

/** A signal is a courtesy to the device: it never stands in the way of the page. */
async function quietly(call: (() => Promise<void>) | null): Promise<void> {
    try {
        await call?.();
    } catch {
        // Not supported here, or refused by the password manager.
    }
}

/** The passkey was removed from the account: the device can forget it. */
export async function signalRemovedPasskey(rpId: string, credentialId: string): Promise<void> {
    const api = signals();

    await quietly(api?.signalUnknownCredential ? () => api.signalUnknownCredential!({ rpId, credentialId }) : null);
}

/**
 * The full list of passkeys the account accepts, with the current name of the person: passkeys of
 * this account that are not in it (removed earlier, or by an Administrator) are hidden by the device.
 */
export async function signalAcceptedPasskeys(account: PasskeyAccount, credentialIds: string[]): Promise<void> {
    const api = signals();
    const { rp_id: rpId, user_id: userId } = account;

    await quietly(api?.signalAllAcceptedCredentials ? () => api.signalAllAcceptedCredentials!({ rpId, userId, allAcceptedCredentialIds: credentialIds }) : null);

    if (credentialIds.length > 0) {
        await quietly(api?.signalCurrentUserDetails ? () => api.signalCurrentUserDetails!({ rpId, userId, name: account.name, displayName: account.display_name }) : null);
    }
}
