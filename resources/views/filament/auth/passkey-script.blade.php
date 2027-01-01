{{-- Helpers for the passkey views (filament.auth.passkey-sign-in and filament.auth.passkeys):
     the JSON options of App\Services\Auth\Passkeys to the objects the WebAuthn API takes,
     and a PublicKeyCredential back to JSON. --}}
<script>
    window.NexusdavPasskeys ??= (() => {
        const bytes = (value) => {
            const base64 = value.replace(/-/g, '+').replace(/_/g, '/')

            return Uint8Array.from(atob(base64 + '='.repeat((4 - (base64.length % 4)) % 4)), (c) => c.charCodeAt(0))
        }

        const text = (buffer) => {
            let binary = ''

            for (const byte of new Uint8Array(buffer)) {
                binary += String.fromCharCode(byte)
            }

            return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
        }

        const descriptors = (list) => (list ?? []).map((item) => ({ ...item, id: bytes(item.id) }))

        return {
            creationOptions: (json) => {
                const options = JSON.parse(json)

                options.challenge = bytes(options.challenge)
                options.user.id = bytes(options.user.id)
                options.excludeCredentials = descriptors(options.excludeCredentials)

                return options
            },

            requestOptions: (json) => {
                const options = JSON.parse(json)

                options.challenge = bytes(options.challenge)
                options.allowCredentials = descriptors(options.allowCredentials)

                return options
            },

            serialize: (credential) => {
                const answer = credential.response
                const response = { clientDataJSON: text(answer.clientDataJSON) }

                if (answer.attestationObject) {
                    response.attestationObject = text(answer.attestationObject)
                    response.transports = typeof answer.getTransports === 'function' ? answer.getTransports() : []
                } else {
                    response.authenticatorData = text(answer.authenticatorData)
                    response.signature = text(answer.signature)
                    response.userHandle = answer.userHandle ? text(answer.userHandle) : null
                }

                return JSON.stringify({
                    id: credential.id,
                    rawId: text(credential.rawId),
                    type: credential.type,
                    response,
                    clientExtensionResults: typeof credential.getClientExtensionResults === 'function' ? credential.getClientExtensionResults() : {},
                })
            },
        }
    })()
</script>
