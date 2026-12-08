<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\OrderService;
use PDO;

final class OrderController
{
    private OrderService $orders;

    public function __construct(private readonly PDO $database)
    {
        $this->orders = new OrderService($database);
    }

    public function create(Request $request): Response
    {
        $employer = AuthGuard::requireRole($this->database, 'employer');
        $order = $this->orders->create($employer['id'], $request->json());

        return Response::json(['data' => ['order' => $order]], 201);
    }

    public function openForEditor(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');
        $limit = filter_var($request->query()['limit'] ?? 30, FILTER_VALIDATE_INT);
        $orders = $this->orders->openForEditor($editor['id'], $limit === false ? 30 : $limit);

        return Response::json(['data' => ['orders' => $orders]]);
    }

    public function mine(Request $request): Response
    {
        $employer = AuthGuard::requireRole($this->database, 'employer');
        $limit = filter_var($request->query()['limit'] ?? 30, FILTER_VALIDATE_INT);
        $orders = $this->orders->forEmployer($employer['id'], $limit === false ? 30 : $limit);

        return Response::json(['data' => ['orders' => $orders]]);
    }
    public function cancel(Request $request): Response
    {
        $employer = AuthGuard::requireRole($this->database, 'employer');
        $orderId = filter_var($request->json()['order_id'] ?? null, FILTER_VALIDATE_INT);
        if ($orderId === false || $orderId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ سفارش معتبر نیست.');
        }

        $this->orders->cancel($employer['id'], (int) $orderId);

        return Response::json(['data' => ['cancelled' => true]]);
    }

}
