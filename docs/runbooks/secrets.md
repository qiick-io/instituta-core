# Secrets runbook

Every secret this product uses: where it lives, what it protects, how to rotate it and what the rotation breaks (fleet convention F20). One row per variable of `.env.example` whose name ends in `KEY`, `SECRET`, `TOKEN`, `PASSWORD` or `DSN`, and per key file. Production values never go in git.

| Secret        | Lives in                     | Protects                                                  | Rotate with                                                    | Rotation breaks                     | Rotated |
| ------------- | ---------------------------- | --------------------------------------------------------- | -------------------------------------------------------------- | ----------------------------------- | ------- |
| `APP_KEY`     | the server's `.env` (sealed) | sessions, signed URLs, encrypted casts and stored secrets | new key in `APP_KEY`, the old one first in `APP_PREVIOUS_KEYS` | nothing while the old key is listed, except brain usage by section (see below) | on leak |
| `DB_PASSWORD` | the server's `.env`          | the database                                              | change the database user's password, then `.env`, then restart | connections until the restart       | yearly  |
| `PASSKEYS_USER_HANDLE_SECRET` | the server's sealed environment | stable WebAuthn user handles across app-key rotations | keep it stable during routine rotation and coordinate passkey re-enrolment if compromised | existing passkeys may need re-enrolment | on leak |
| `ANTHROPIC_API_KEY` | the server's sealed environment | Anthropic calls and quota | Anthropic console, then redeploy | calls using the revoked key | on leak |
| `AZURE_OPENAI_API_KEY` | the server's sealed environment | Azure OpenAI calls and quota | Azure resource keys, then redeploy | calls using the revoked key | on leak |
| `AWS_BEARER_TOKEN_BEDROCK` | the server's sealed environment | Bedrock calls and quota | Bedrock API key console, then redeploy | calls using the revoked token | on leak |
| `AWS_SESSION_TOKEN` | the server's sealed environment | temporary AWS session access | reissue the AWS temporary credential set, then redeploy | calls using the expired or revoked session | on expiry or leak |
| `COHERE_API_KEY` | the server's sealed environment | Cohere calls and quota | Cohere console, then redeploy | calls using the revoked key | on leak |
| `DEEPSEEK_API_KEY` | the server's sealed environment | DeepSeek calls and quota | DeepSeek console, then redeploy | calls using the revoked key | on leak |
| `ELEVENLABS_API_KEY` | the server's sealed environment | ElevenLabs calls and quota | ElevenLabs console, then redeploy | calls using the revoked key | on leak |
| `GEMINI_API_KEY` | the server's sealed environment | Gemini calls and quota | Google AI Studio, then redeploy | calls using the revoked key | on leak |
| `GROQ_API_KEY` | the server's sealed environment | Groq calls and quota | Groq console, then redeploy | calls using the revoked key | on leak |
| `JINA_API_KEY` | the server's sealed environment | Jina calls and quota | Jina console, then redeploy | calls using the revoked key | on leak |
| `MISTRAL_API_KEY` | the server's sealed environment | Mistral calls and quota | Mistral console, then redeploy | calls using the revoked key | on leak |
| `OLLAMA_API_KEY` | the server's sealed environment | authenticated Ollama calls | Ollama credential issuer, then redeploy | calls using the revoked key | on leak |
| `OPENAI_API_KEY` | the server's sealed environment | OpenAI calls and quota | OpenAI project keys, then redeploy | calls using the revoked key | on leak |
| `OPENROUTER_API_KEY` | the server's sealed environment | OpenRouter calls and quota | OpenRouter console, then redeploy | calls using the revoked key | on leak |
| `TYPESAFE_API_KEY` | the server's sealed environment | Typesafe calls and quota | Typesafe console, then redeploy | calls using the revoked key | on leak |
| `VOYAGEAI_API_KEY` | the server's sealed environment | Voyage AI calls and quota | Voyage AI console, then redeploy | calls using the revoked key | on leak |
| `XAI_API_KEY` | the server's sealed environment | xAI calls and quota | xAI console, then redeploy | calls using the revoked key | on leak |

## After a leak

1. Rotate or revoke the leaked secret (table above), first in the provider, then in `.env`, then restart the app, the queue workers and the scheduler.
2. Invalidate what it signed or encrypted: sessions, issued tokens, signed URLs, webhook signatures.
3. Read the activity log for the secret's use since it leaked.
4. Write the incident down (what leaked, when, how, what was rotated) and fix the cause in a PR.

## Activity log after an `APP_KEY` rotation

The activity log is sealed with a key derived from `APP_KEY`, unless `AUDIT_CHAIN_KEY` is set. Keep the old key in `APP_PREVIOUS_KEYS` for as long as you keep the entries it sealed, or `php artisan audit:verify` reports them as changed. Run it after the rotation. Pending erasures under legal hold are encrypted with `APP_KEY` too, and need the old key in the same place.

## Brain usage after an `APP_KEY` rotation

Usage per section is stored under a hash keyed with `APP_KEY`. A new key starts new section histories, even while the old key is listed in `APP_PREVIOUS_KEYS`. The old rows stay until their retention ends, but no longer match a section. Totals per item, product and day continue.

Views by section must show the days before the rotation as missing history, never as zero use. Note the rotation date.

## Phone notification keys

The VAPID key pair identifies the instance to the push services. Instituta creates it on first use and stores it in the `settings` table, encrypted with `APP_KEY`. The database backup contains it, and it can be read only with that key. No page, export or command shows the private key.

Someone with the private key and the address of a phone could send fake notifications. They approve nothing. After a leak, run `php artisan instituta:rotate-push-keys`. It replaces the pair and ends every phone registration, because a registration belongs to one pair. Each person sees a message the next time they open Instituta on the phone and registers it again. Routine rotation is not needed.

If the pair cannot be read, for example because an old `APP_KEY` is missing, nothing is sent and **Settings → General** says so. Instituta does not replace it by itself. Restore the key in `APP_PREVIOUS_KEYS`, or rotate.

## Phones after an `APP_KEY` rotation

The address and keys of a registered phone are encrypted with `APP_KEY`, and a keyed hash finds the phone again. The VAPID key pair is encrypted with it too. Keep the old key in `APP_PREVIOUS_KEYS` so that existing phones keep getting notifications. The hash does not match after the rotation, so the next time a person opens Instituta on that phone, it asks them to register it again.
