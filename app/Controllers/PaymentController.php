<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\PaymentService;
use PDO;

final class PaymentController
{
    private PaymentService $payments;

    public function __construct(private readonly PDO $database)
    {
        $this->payments = new PaymentService($database);
    }

    public function submitReceipt(Request $request): Response
    {
        $employer = AuthGuard::requireRole($this->database, 'employer');
        $input = $request->json();

        $projectId = filter_var($input['project_id'] ?? null, FILTER_VALIDATE_INT);
        $mediaId = filter_var($input['receipt_media_id'] ?? null, FILTER_VALIDATE_INT);
        $amount = $input['amount'] ?? null;
        $paymentType = $input['payment_type'] ?? 'final';

        if ($projectId === false || $projectId < 1 || $mediaId === false || $mediaId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ پروژه یا رسید معتبر نیست.');
        }
        if (!is_string($amount) && !is_int($amount)) {
            throw new HttpException(422, 'validation_error', 'مبلغ پرداخت معتبر نیست.');
        }
        if (!is_string($paymentType)) {
            throw new HttpException(422, 'validation_error', 'نوع پرداخت معتبر نیست.');
        }

        $payment = $this->payments->submitManualReceipt(
            $employer['id'],
            $projectId,
            (string) $amount,
            $mediaId,
            $paymentType
        );

        return Response::json(['data' => ['payment' => $payment]], 201);
    }

    public function pending(Request $request): Response
    {
        AuthGuard::requireAdmin($this->database);

        return Response::json([
            'data' => ['payments' => $this->payments->pendingForReview()],
        ]);
    }

    public function review(Request $request): Response
    {
        $admin = AuthGuard::requireAdmin($this->database);
        $input = $request->json();

        $paymentId = filter_var($input['payment_id'] ?? null, FILTER_VALIDATE_INT);
        $decision = $input['decision'] ?? null;
        $note = $input['note'] ?? null;

        if ($paymentId === false || $paymentId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ رسید معتبر نیست.');
        }
        if (!is_string($decision)) {
            throw new HttpException(422, 'validation_error', 'نتیجهٔ بررسی معتبر نیست.');
        }
        if ($note !== null && !is_string($note)) {
            throw new HttpException(422, 'validation_error', 'توضیح بررسی معتبر نیست.');
        }

        $result = $this->payments->review($admin['id'], $paymentId, $decision, $note);

        return Response::json(['data' => ['review' => $result]]);
    }
}
