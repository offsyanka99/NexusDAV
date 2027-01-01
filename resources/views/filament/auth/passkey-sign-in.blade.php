{{-- "Sign in with a passkey" under the sign-in form (App\Filament\Auth\Login). Shown only
     where the browser can use a passkey for this server: a secure page at the APP_URL origin. --}}
<div
    x-data="{
        supported: false,
        busy: false,
        init() {
            this.supported = window.PublicKeyCredential !== undefined && window.isSecureContext && window.location.origin === @js($origin)
        },
        async signIn() {
            if (this.busy) {
                return
            }

            this.busy = true

            try {
                const options = await $wire.passkeyOptions()

                if (! options) {
                    return
                }

                const credential = await navigator.credentials.get({ publicKey: window.NexusdavPasskeys.requestOptions(options) })

                if (credential) {
                    await $wire.passkeySignIn(window.NexusdavPasskeys.serialize(credential))
                }
            } catch (error) {
                if (error?.name !== 'NotAllowedError' && error?.name !== 'AbortError') {
                    $wire.passkeyNotUsed()
                }
            } finally {
                this.busy = false
            }
        },
    }"
    x-show="supported"
    x-cloak
    style="display: grid; gap: 1rem;"
>
    <div style="display: flex; align-items: center; gap: 0.75rem; font-size: 0.875rem; color: var(--gray-500);">
        <span style="flex: 1; height: 1px; background: currentColor; opacity: 0.3;"></span>
        {{ __('or') }}
        <span style="flex: 1; height: 1px; background: currentColor; opacity: 0.3;"></span>
    </div>

    <x-filament::button color="gray" icon="heroicon-o-finger-print" x-on:click="signIn()" x-bind:disabled="busy" style="width: 100%;">
        {{ __('Sign in with a passkey') }}
    </x-filament::button>
</div>
