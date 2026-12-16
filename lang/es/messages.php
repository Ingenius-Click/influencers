<?php

return [
    'code' => [
        'not_found' => 'Código no encontrado.',
        'format' => 'El código debe tener entre 4 y 6 letras o números.',
        'taken' => 'Ese código ya está en uso.',
        'collision' => 'El código coincide con el nombre o SKU de un producto, una variante o una categoría.',
        'campaign_taken' => 'Este influencer ya tiene un código para esa campaña.',
        'has_attributions' => 'El código tiene pedidos atribuidos y no se puede borrar.',
    ],
    'campaign' => [
        'not_influencer' => 'La campaña no es de influencer.',
        'status' => [
            'active' => 'Activa',
            'paused' => 'Pausada',
            'scheduled' => 'Programada',
            'finished' => 'Finalizada',
        ],
    ],
    'influencers_fetched' => 'Influencers obtenidos',
    'influencer_fetched' => 'Influencer obtenido',
    'influencer_created' => 'Influencer creado',
    'influencer_updated' => 'Influencer actualizado',
    'influencer_deleted' => 'Influencer eliminado',
    'code_created' => 'Código creado',
    'code_updated' => 'Código actualizado',
    'code_deleted' => 'Código eliminado',
    'code_resolved' => 'Código resuelto',
    'code_suggested' => 'Código sugerido',
    'features' => [
        'influencer_report' => 'Reporte de influencers',
    ],
    'report_fetched' => 'Reporte obtenido',
    'active_codes_fetched' => 'Códigos activos obtenidos',
    'code_sent' => 'Código enviado al influencer',
    'send' => [
        'notifications_disabled' => 'El email del código está desactivado: activa la notificación «Código de influencer asignado» (influencer.code_assigned) en la configuración de notificaciones.',
        'no_email' => 'El influencer no tiene email.',
    ],
    'email' => [
        'admin_sent' => 'Se envió el código :code a @:alias para la campaña :campaign.',
        'code_assigned_label' => 'Código de influencer asignado',
        'code_assigned_description' => 'Se envía al influencer con su código y la campaña',
        'greeting' => 'Hola :name,',
        'intro' => 'Este es tu código para la campaña :campaign:',
        'valid_until' => 'Válido hasta el :date.',
    ],
];
