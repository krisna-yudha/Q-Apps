<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait AuthorizesRoles
{
    protected function resolveAuthenticatedUser(Request $request): ?User
    {
        $user = $request->user('sanctum') ?: $request->user();
        if ($user instanceof User) {
            return $user;
        }
        return null;
    }

    protected function normalizedRole(?object $user): string
    {
        return strtolower(trim((string)($user?->role ?? '')));
    }

    protected function isSupervisorRole(?object $user): bool
    {
        if (!$user) {
            return false;
        }
        return in_array($this->normalizedRole($user), ['supervisor', 'admin', 'superadmin'], true);
    }

    protected function isQaRole(?object $user): bool
    {
        if (!$user) {
            return false;
        }
        return in_array($this->normalizedRole($user), ['quality_assurance', 'qa'], true);
    }

    /**
     * Blind Audit Rule (AGENTS.md §7):
     * TL, Trainer, Agent, dan pengguna tak terautentikasi DILARANG melihat identitas QA Evaluator.
     * Hanya Supervisor/Admin/Superadmin & QA Evaluator yang berhak melihat nama evaluator QA.
     */
    protected function isBlindToQaRole(?object $user): bool
    {
        if (!$user) {
            return true;
        }
        if ($this->isSupervisorRole($user) || $this->isQaRole($user)) {
            return false;
        }
        return true;
    }

    protected function requireAuthenticated(Request $request): ?JsonResponse
    {
        if (!$this->resolveAuthenticatedUser($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Sesi tidak valid atau belum login (Unauthenticated).',
            ], 401);
        }
        return null;
    }

    protected function requireSupervisor(Request $request, string $message = 'Akses ditolak. Fitur ini hanya dapat dijalankan oleh Supervisor / Admin QA.'): ?JsonResponse
    {
        if ($authErr = $this->requireAuthenticated($request)) {
            return $authErr;
        }
        $user = $this->resolveAuthenticatedUser($request);
        if (!$this->isSupervisorRole($user)) {
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 403);
        }
        return null;
    }

    protected function requireQaOrSupervisor(Request $request, string $message = 'Akses ditolak. Fitur ini hanya untuk QA Evaluator atau Supervisor.'): ?JsonResponse
    {
        if ($authErr = $this->requireAuthenticated($request)) {
            return $authErr;
        }
        $user = $this->resolveAuthenticatedUser($request);
        if (!$this->isSupervisorRole($user) && !$this->isQaRole($user)) {
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 403);
        }
        return null;
    }
}
