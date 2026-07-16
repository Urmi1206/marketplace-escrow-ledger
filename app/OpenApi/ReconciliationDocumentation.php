<?php

declare(strict_types=1);

namespace App\OpenApi;

use OpenApi\Attributes as OA;

/**
 * Documents CLI-only reconciliation so the tag and schema appear in Swagger UI.
 * This path is not registered in Laravel routes.
 */
#[OA\Get(
    path: '/_docs/reconciliation',
    operationId: 'docsReconciliationCli',
    summary: 'Ledger reconciliation (CLI only — not an HTTP endpoint)',
    description: <<<'MD'
**This is documentation only.** There is no HTTP route for reconciliation.

Run the read-only Artisan command:

```bash
php artisan ledger:reconcile
```

The command writes a JSON report matching the `ReconciliationReport` schema (typically under `storage/app/reconciliation/`). It is scheduled daily.
MD
    ,
    tags: ['Reconciliation'],
    deprecated: true,
    responses: [
        new OA\Response(
            response: 200,
            description: 'Illustrative payload of the JSON report written by the CLI (not returned over HTTP)',
            content: new OA\JsonContent(
                ref: '#/components/schemas/ReconciliationReport',
                example: [
                    'generated_at' => '2026-07-16T18:00:00+00:00',
                    'accounts_checked' => 12,
                    'wallets_checked' => 3,
                    'payments_checked' => 5,
                    'holds_checked' => 2,
                    'transactions_checked' => 40,
                    'discrepancies_found' => 0,
                    'warnings' => [],
                    'discrepancies' => [],
                    'checks' => [
                        'ledger_balanced' => true,
                        'wallet_balances_match' => true,
                        'holds_valid' => true,
                        'money_conserved' => true,
                    ],
                    'report_path' => 'storage/app/reconciliation/report-2026-07-16.json',
                ],
            ),
        ),
    ],
)]
final class ReconciliationDocumentation {}
