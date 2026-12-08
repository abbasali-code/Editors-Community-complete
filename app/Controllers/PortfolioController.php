<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuthGuard;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\PortfolioService;
use PDO;

final class PortfolioController
{
    private PortfolioService $portfolio;

    public function __construct(PDO $database)
    {
        $this->portfolio = new PortfolioService($database);
        $this->database = $database;
    }

    private readonly PDO $database;

    public function publicForEditor(Request $request): Response
    {
        $editorId = filter_var($request->query()['editor_id'] ?? null, FILTER_VALIDATE_INT);
        if ($editorId === false || $editorId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ ادیتور معتبر نیست.');
        }

        return Response::json([
            'data' => ['portfolio' => $this->portfolio->publicForEditor($editorId)],
        ]);
    }

    public function mine(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');

        return Response::json([
            'data' => ['portfolio' => $this->portfolio->mine($editor['id'])],
        ]);
    }

    public function create(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');
        $item = $this->portfolio->create($editor['id'], $request->json());

        return Response::json(['data' => ['item' => $item]], 201);
    }

    public function update(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');
        $item = $this->portfolio->update($editor['id'], $request->json());

        return Response::json(['data' => ['item' => $item]]);
    }

    public function delete(Request $request): Response
    {
        $editor = AuthGuard::requireRole($this->database, 'editor');
        $portfolioId = filter_var($request->json()['portfolio_id'] ?? null, FILTER_VALIDATE_INT);

        if ($portfolioId === false || $portfolioId < 1) {
            throw new HttpException(422, 'validation_error', 'شناسهٔ نمونه‌کار معتبر نیست.');
        }

        $this->portfolio->delete($editor['id'], $portfolioId);

        return Response::json(['data' => ['deleted' => true]]);
    }
}
