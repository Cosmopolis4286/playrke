<?php

return [
    // Objetivo (horas) para resolver una revisión manual (KYC, depósitos y retiros).
    'sla_hours' => (int) env('REVIEW_SLA_HOURS', 24),
];
