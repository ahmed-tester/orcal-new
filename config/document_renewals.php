<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Enable Document Renewals Module
    |--------------------------------------------------------------------------
    |
    | Controls whether the Document Renewals page and scheduled expiry scan
    | are active. Set to true when ready to enable in production.
    |
    */
    'enabled' => true,

    /*
    |--------------------------------------------------------------------------
    | Active Renewal Workflow Version
    |--------------------------------------------------------------------------
    |
    | 1 = Legacy workflow (Layer 1 manager claim + treasury closes directly).
    | 2 = Shared Owner + Layer 3 supervisor claim + Treasury review + Layer 1
    |     manager final approval. Keep at 1 until Batch 2B (Stage 3 manager
    |     approval) is complete and verified.
    |
    */
    'workflow_version' => 2,
];
