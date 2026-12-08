<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\OfferService;
use PDO;

final class OfferController
{
    private OfferService $offers;

    public function __construct(private readonly PDO $database)
    {
        $this->offers = new OfferService($database);
    }

    public function create(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');
        $offer = $this->offers->create($editor['id'], $request->json());

        return Response::json(['data' => ['offer' => $offer]], 201);
    }

    public function mine(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');

        return Response::json([
            'data' => ['offers' => $this->offers->mine($editor['id'])],
        ]);
    }

    public function forOrder(Request $request): Response
    {
        $employer = AuthGuard::requireRole($this->database, 'employer');
        $orderId = filter_var($request->query()['order_id'] ?? null, FILTER_VALIDATE_INT);

        if ($orderId === false || $orderId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ سفارش معتبر نیست.', [
                'order_id' => 'invalid_id',
            ]);
        }

        return Response::json([
            'data' => ['offers' => $this->offers->forOrder($employer['id'], $orderId)],
        ]);
    }

    public function accept(Request $request): Response
    {
        $employer = AuthGuard::requireRole($this->database, 'employer');
        $offerId = filter_var($request->json()['offer_id'] ?? null, FILTER_VALIDATE_INT);

        if ($offerId === false || $offerId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ پیشنهاد معتبر نیست.', [
                'offer_id' => 'invalid_id',
            ]);
        }

        $project = $this->offers->accept($employer['id'], $offerId);

        return Response::json(['data' => ['project' => $project]], 201);
    }

    public function reject(Request $request): Response
    {
        $employer = AuthGuard::requireRole($this->database, 'employer');
        $offerId = filter_var($request->json()['offer_id'] ?? null, FILTER_VALIDATE_INT);

        if ($offerId === false || $offerId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ پیشنهاد معتبر نیست.', [
                'offer_id' => 'invalid_id',
            ]);
        }

        $this->offers->reject($employer['id'], $offerId);

        return Response::json(['data' => ['rejected' => true]]);
    }
}
