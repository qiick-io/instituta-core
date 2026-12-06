<?php

declare(strict_types=1);

/**
 * Default Instituta transactional email copy (it).
 * Instance admins may override these per locale in Settings → Mail.
 */
return [

    'verification' => [
        'subject' => 'Verifica il tuo indirizzo email',
        'body' => 'Fai clic sul pulsante qui sotto per verificare il tuo indirizzo email su {{app_name}}.

Se non hai creato un account su {{app_name}}, puoi ignorare questa email.',
        'action_label' => 'Verifica email',
    ],

    'reset' => [
        'subject' => 'Reimposta la password',
        'body' => 'Hai ricevuto questa email perché è stata richiesta la reimpostazione della password per il tuo account {{app_name}}.

Questo collegamento scade tra {{expire_minutes}} minuti.

Se non hai richiesto la reimpostazione su {{app_name}}, non è necessaria alcuna azione.',
        'action_label' => 'Reimposta password',
    ],

    'invitation' => [
        'subject' => 'Sei invitato a {{organization_name}}',
        'body' => 'Sei stato invitato a unirti all\'organizzazione {{organization_name}} su {{app_name}}.

Questo collegamento scade. Se non ti aspettavi questa email, puoi ignorarla.',
        'action_label' => 'Accetta invito',
    ],

];
