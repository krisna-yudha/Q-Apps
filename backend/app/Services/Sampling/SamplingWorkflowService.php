<?php

namespace App\Services\Sampling;

use App\Models\EvaluatorSampling;
use App\Models\SamplingAssignment;
use App\Models\SamplingReassignmentLog;
use Illuminate\Support\Facades\DB;

class SamplingWorkflowService
{
    /**
     * Start evaluation on an assigned ticket (Status: On Cek / IN_PROGRESS).
     */
    public static function startAssessment(int $assignmentId): SamplingAssignment
    {
        $assignment = SamplingAssignment::findOrFail($assignmentId);
        $periodCode = $assignment->period ? $assignment->period->period_code : now()->format('Y-m');
        SamplingQaAttendanceService::assertQaOnDuty($assignment->evaluator_name, $periodCode);

        if ($assignment->status === 'ASSIGNED' || $assignment->status === 'PENDING' || $assignment->status === 'ABANDONED') {
            $assignment->update([
                'status' => 'IN_PROGRESS',
                'started_at' => now(),
            ]);
        }

        return $assignment->fresh();
    }

    /**
     * Hold / Postpone evaluation on an active ticket (Status: Pending / PENDING).
     */
    public static function holdAssessment(int $assignmentId, ?string $reason = null): SamplingAssignment
    {
        $assignment = SamplingAssignment::findOrFail($assignmentId);
        $periodCode = $assignment->period ? $assignment->period->period_code : now()->format('Y-m');
        SamplingQaAttendanceService::assertQaOnDuty($assignment->evaluator_name, $periodCode);

        $assignment->update([
            'status' => 'PENDING',
            'hold_at' => now(),
            'started_at' => null, // Reset started_at so it does not trigger stalled audit alert
            'notes' => $reason ?: $assignment->notes,
        ]);

        return $assignment->fresh();
    }

    /**
     * Abandon an active or pending ticket (Status: Abandoned / ABANDONED).
     */
    public static function abandonAssessment(int $assignmentId, string $reason): SamplingAssignment
    {
        $assignment = SamplingAssignment::findOrFail($assignmentId);
        $periodCode = $assignment->period ? $assignment->period->period_code : now()->format('Y-m');
        SamplingQaAttendanceService::assertQaOnDuty($assignment->evaluator_name, $periodCode);

        $assignment->update([
            'status' => 'ABANDONED',
            'skip_reason' => $reason,
            'notes' => $reason,
            'abandoned_at' => now(),
        ]);

        if ($assignment->period) {
            SamplingTargetEngineService::syncActuals($assignment->period->period_code);
        }

        return $assignment->fresh();
    }

    /**
     * Complete evaluation with CA Score & FCR (Status: Sudah Dicek / COMPLETED).
     */
    public static function completeAssessment(int $assignmentId, array $data): SamplingAssignment
    {
        $assignment = SamplingAssignment::findOrFail($assignmentId);
        $periodCode = $assignment->period ? $assignment->period->period_code : now()->format('Y-m');
        SamplingQaAttendanceService::assertQaOnDuty($assignment->evaluator_name, $periodCode);

        DB::beginTransaction();
        try {
            $updatePayload = [
                'status' => 'COMPLETED',
                'score_ca' => isset($data['score_ca']) ? (float)$data['score_ca'] : 90.0,
                'fcr' => isset($data['fcr']) ? strtoupper($data['fcr']) : 'YA',
                'notes' => $data['notes'] ?? null,
                'completed_at' => now(),
            ];

            if (isset($data['is_bad_rating'])) {
                $updatePayload['is_bad_rating'] = filter_var($data['is_bad_rating'], FILTER_VALIDATE_BOOLEAN);
            }
            if (isset($data['csat_rating'])) {
                $updatePayload['csat_rating'] = (int)$data['csat_rating'];
            }
            if (isset($data['bad_rating_reason'])) {
                $updatePayload['bad_rating_reason'] = $data['bad_rating_reason'];
            }

            $assignment->update($updatePayload);

            // Sync evaluator actuals
            $period = $assignment->period;
            if ($period) {
                SamplingTargetEngineService::syncActuals($period->period_code);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $assignment->fresh();
    }

    /**
     * Revert assessment status back to IN_PROGRESS (Belum Dicek / On Cek).
     */
    public static function uncompleteAssessment(int $assignmentId): SamplingAssignment
    {
        $assignment = SamplingAssignment::findOrFail($assignmentId);
        $periodCode = $assignment->period ? $assignment->period->period_code : now()->format('Y-m');
        SamplingQaAttendanceService::assertQaOnDuty($assignment->evaluator_name, $periodCode);

        DB::beginTransaction();
        try {
            $assignment->update([
                'status' => 'IN_PROGRESS',
                'completed_at' => null,
            ]);

            // Sync evaluator actuals
            $period = $assignment->period;
            if ($period) {
                SamplingTargetEngineService::syncActuals($period->period_code);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $assignment->fresh();
    }

    /**
     * Skip an assigned ticket with valid operational reason.
     */
    public static function skipAssessment(int $assignmentId, string $reason): SamplingAssignment
    {
        $assignment = SamplingAssignment::findOrFail($assignmentId);
        $periodCode = $assignment->period ? $assignment->period->period_code : now()->format('Y-m');
        SamplingQaAttendanceService::assertQaOnDuty($assignment->evaluator_name, $periodCode);

        $assignment->update([
            'status' => 'SKIPPED',
            'skip_reason' => $reason,
            'completed_at' => now(),
            'abandoned_at' => now(),
        ]);

        if ($assignment->period) {
            SamplingTargetEngineService::syncActuals($assignment->period->period_code);
        }

        return $assignment->fresh();
    }

    /**
     * Reassign ticket from one evaluator to another (Supervisor action).
     */
    public static function reassignAssessment(
        int $assignmentId,
        string $toEvaluator,
        string $reason,
        string $reassignedBy = 'Supervisor'
    ): SamplingAssignment {
        $assignment = SamplingAssignment::findOrFail($assignmentId);
        $fromEvaluator = $assignment->evaluator_name;
        $period = $assignment->period;

        // Cek apakah QA tujuan sudah memiliki slot CSO ini pada Target 1 (Tgl 1–15) / Target 2 (Tgl 16–Akhir)
        if ($period && $assignment->agent_id && strcasecmp(trim((string)$fromEvaluator), trim((string)$toEvaluator)) !== 0) {
            $halfKey = $assignment->assigned_at
                ? SamplingTargetEngineService::getHalfPeriodKey(\Carbon\Carbon::parse($assignment->assigned_at))
                : SamplingTargetEngineService::getHalfPeriodKey(now());

            $stickyMap = SamplingTargetEngineService::getStickyLockedMap($period);
            $qaLookup = SamplingTargetEngineService::buildQaCanonicalLookup(array_keys($stickyMap['per_qa_agents'] ?? []));
            $canonTo = SamplingTargetEngineService::resolveCanonicalQaName($toEvaluator, $qaLookup);
            $alreadyLocked = !empty($stickyMap['per_qa_agents'][$canonTo][$halfKey][(int)$assignment->agent_id]);

            $alreadyAssigned = SamplingAssignment::where('sampling_period_id', $period->id)
                ->where('id', '!=', $assignment->id)
                ->where('agent_id', $assignment->agent_id)
                ->where('status', '!=', 'CANCELLED')
                ->where('evaluator_name', $toEvaluator)
                ->get(['assigned_at', 'created_at'])
                ->contains(function ($ea) use ($halfKey) {
                    $eaHalf = SamplingTargetEngineService::getHalfPeriodKey(\Carbon\Carbon::parse($ea->assigned_at ?: $ea->created_at ?: now()));
                    return $eaHalf === $halfKey;
                });

            if ($alreadyLocked || $alreadyAssigned) {
                $halfLabel = ($halfKey === '2w_awal') ? 'Target 1 (Tgl 1–15)' : 'Target 2 (Tgl 16–Akhir Bulan)';
                throw new \InvalidArgumentException("QA tujuan ({$toEvaluator}) sudah memiliki slot sampling untuk CSO ini pada {$halfLabel}. Pilih QA lain yang slot CSO-nya masih 0.");
            }
        }

        DB::beginTransaction();
        try {
            // Log reassignment
            SamplingReassignmentLog::create([
                'assignment_id' => $assignment->id,
                'from_evaluator' => $fromEvaluator,
                'to_evaluator' => $toEvaluator,
                'reassigned_by' => $reassignedBy,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            // Update assignment
            $assignment->update([
                'evaluator_name' => $toEvaluator,
                'reassigned_from' => $fromEvaluator,
                'status' => 'ASSIGNED',
                'started_at' => null,
                'completed_at' => null,
            ]);

            if ($period) {
                SamplingTargetEngineService::lockCsoTargetsFromAssignments($period, [$assignment]);
                SamplingTargetEngineService::syncActuals($period->period_code);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $assignment->fresh();
    }

    /**
     * Reopen an active, pending, or abandoned ticket for evaluation within validity or SPV authorization.
     */
    public static function reopenAssessment(int $assignmentId, ?string $reason = null): SamplingAssignment
    {
        $assignment = SamplingAssignment::findOrFail($assignmentId);
        $periodCode = $assignment->period ? $assignment->period->period_code : now()->format('Y-m');
        SamplingQaAttendanceService::assertQaOnDuty($assignment->evaluator_name, $periodCode);

        DB::beginTransaction();
        try {
            $notes = $assignment->notes;
            if ($reason) {
                $notes = $notes ? "{$notes} | Reopen: {$reason}" : "Reopen: {$reason}";
            }

            $assignment->update([
                'status' => 'IN_PROGRESS',
                'started_at' => now(),
                'hold_at' => null,
                'abandoned_at' => null,
                'skip_reason' => null,
                'valid_until' => now()->addDays(7)->endOfDay(),
                'notes' => $notes,
            ]);

            // Sync evaluator actuals if needed
            $period = $assignment->period;
            if ($period) {
                SamplingTargetEngineService::syncActuals($period->period_code);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $assignment->fresh();
    }
}


