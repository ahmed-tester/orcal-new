<?php

namespace App\Http\Controllers;

use App\Models\FinancialReceipt;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Services\Financial\Approvals\ApprovalWorkflowService;
use App\Services\Installments\InstallmentApprovalData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class FinancialApprovalProofController extends Controller
{
    /**
     * Only files under dedicated private installment proof directories are permitted.
     *
     * @var list<string>
     */
    private const ALLOWED_PROOF_PREFIXES = [
        'private/installment-disbursement-proofs/',
        'private/installment-repayment-proofs/',
        'private/installment-refund-proofs/',
    ];

    /**
     * MIME types safe for inline browser preview (blocks SVG/HTML/JS XSS).
     *
     * @var list<string>
     */
    private const SAFE_INLINE_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    public function show(Request $httpRequest, FinancialApprovalRequest $financialApprovalRequest, string $kind = 'request'): Response
    {
        $user = $httpRequest->user();
        abort_unless($user !== null && ApprovalWorkflowService::canViewRequest($user, $financialApprovalRequest), 403);

        $path = $this->resolveAuthorizedProofPath($financialApprovalRequest, $kind);
        abort_if($path === null || ! $this->isAllowedPrivateProofPath($path), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        $filename = basename($path);
        $mimeType = (string) ($disk->mimeType($path) ?: 'application/octet-stream');
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ];

        $canPreviewInline = ! $httpRequest->boolean('download')
            && in_array($mimeType, self::SAFE_INLINE_MIMES, true);

        if (! $canPreviewInline) {
            return $disk->download($path, $filename, $headers);
        }

        return $disk->response($path, $filename, $headers);
    }

    protected function resolveAuthorizedProofPath(FinancialApprovalRequest $request, string $kind): ?string
    {
        if (! $request->isInstallment()) {
            return null;
        }

        if ($kind === 'refund') {
            if (InstallmentApprovalData::isDirectRequest($request)) {
                return $request->metadata['direct_cash']['refund']['proof_path'] ?? null;
            }

            $receipt = FinancialReceipt::query()
                ->forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, (int) $request->id)
                ->first();

            $refundProof = $receipt?->metadata['rejected_cash_settlement']['proof_path'] ?? null;

            return is_string($refundProof) && trim($refundProof) !== '' ? trim($refundProof) : null;
        }

        if ($kind !== 'request') {
            return null;
        }

        $receipt = FinancialReceipt::query()
            ->forSource(FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL, (int) $request->id)
            ->first();

        if ($receipt && is_string($receipt->proof_path) && trim($receipt->proof_path) !== '') {
            return trim($receipt->proof_path);
        }

        try {
            $payload = InstallmentApprovalData::fromRequest($request);
            $proof = $payload->details['proof_path'] ?? null;

            return is_string($proof) && trim($proof) !== '' ? trim($proof) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    protected function isAllowedPrivateProofPath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);

        if (str_contains($normalized, '..')
            || str_contains($normalized, "\0")
            || str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
            return false;
        }

        foreach (self::ALLOWED_PROOF_PREFIXES as $prefix) {
            if (str_starts_with($normalized, $prefix) && strlen($normalized) > strlen($prefix)) {
                return true;
            }
        }

        return false;
    }
}
