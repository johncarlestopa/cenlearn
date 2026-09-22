<?php
/**
 * CenLearn LMS — Centralized Grading Engine
 *
 * Standardization Pipeline:
 * RAW SCORE -> TRANSMUTED GRADE -> COMPONENT WEIGHT -> FINAL GRADE
 *
 * Transmutation Formula:
 * Transmuted Grade = (Raw Score / Total Items) * (100 - Base Grade) + Base Grade
 *
 * Standard Component Weights:
 * - Performance Task: 20% (0.20)
 * - Exam:             40% (0.40)
 * - Quiz:             20% (0.20)
 * - Deportment:       10% (0.10)
 * - Attendance:       10% (0.10)
 * Total:             100%
 */

class GradingEngine {

    const DEFAULT_WEIGHTS = [
        'performance_pct' => 20,
        'exam_pct'        => 40,
        'written_pct'     => 20, // Quiz
        'deportment_pct'  => 10,
        'attendance_pct'  => 10,
        'midterm_weight'  => 40,
        'final_weight'    => 60,
        'base_grade'      => 50
    ];

    /**
     * Calculate Transmuted Grade from Raw Score and Total Items.
     * Formula: (Raw Score / Total Items) * (100 - Base Grade) + Base Grade
     *
     * @param float|int|null $rawScore
     * @param float|int $totalItems
     * @param float|int $baseGrade
     * @return float|null
     */
    public static function calculateTransmutedGrade($rawScore, $totalItems, $baseGrade = 50) {
        if ($rawScore === null || $totalItems <= 0) {
            return null;
        }
        $total = floatval($totalItems);
        $raw = max(0, min($total, floatval($rawScore)));

        $base = is_numeric($baseGrade) ? floatval($baseGrade) : 50.0;
        if ($base < 0 || $base > 100) {
            $base = 50.0;
        }

        $scale = 100.0 - $base;
        $transmuted = ($raw / $total) * $scale + $base;
        if ($transmuted > 100) $transmuted = 100.0;
        if ($transmuted < 0) $transmuted = 0.0;
        return round($transmuted, 2);
    }

    /**
     * Calculate Weighted Component Contribution.
     * Formula: Transmuted Grade * Component Weight (decimal)
     *
     * @param float|null $transmutedGrade
     * @param float|int $weightPct (e.g. 20 for 20%)
     * @return float
     */
    public static function calculateWeightedContribution($transmutedGrade, $weightPct) {
        if ($transmutedGrade === null) {
            return 0.00;
        }
        $decimalWeight = floatval($weightPct) / 100.0;
        return round(floatval($transmutedGrade) * $decimalWeight, 2);
    }

    /**
     * Validate configured weights total exactly 100%.
     *
     * @param array $weights
     * @return array ['valid' => bool, 'sum' => float, 'error' => string|null]
     */
    public static function validateWeights($weights) {
        $perf = floatval($weights['performance_pct'] ?? self::DEFAULT_WEIGHTS['performance_pct']);
        $exam = floatval($weights['exam_pct']        ?? self::DEFAULT_WEIGHTS['exam_pct']);
        $quiz = floatval($weights['written_pct']     ?? self::DEFAULT_WEIGHTS['written_pct']);
        $dep  = floatval($weights['deportment_pct']  ?? self::DEFAULT_WEIGHTS['deportment_pct']);
        $att  = floatval($weights['attendance_pct']  ?? self::DEFAULT_WEIGHTS['attendance_pct']);

        $extraSum = 0;
        if (!empty($weights['extra_weights'])) {
            $extras = is_array($weights['extra_weights']) ? $weights['extra_weights'] : json_decode($weights['extra_weights'], true);
            if (is_array($extras)) {
                $extraSum = array_sum(array_column($extras, 'pct'));
            }
        }

        $sum = round($perf + $exam + $quiz + $dep + $att + $extraSum, 2);
        if ($sum !== 100.00 && $sum !== 100) {
            return [
                'valid' => false,
                'sum'   => $sum,
                'error' => "Weights total {$sum}%, but must equal exactly 100% (Performance: {$perf}%, Exam: {$exam}%, Quiz: {$quiz}%, Deportment: {$dep}%, Attendance: {$att}%)."
            ];
        }
        return ['valid' => true, 'sum' => 100, 'error' => null];
    }

    /**
     * Compute Student Grade for a term using standardized pipeline:
     * RAW SCORE -> TRANSMUTED GRADE -> COMPONENT WEIGHT -> FINAL GRADE
     *
     * @param string $studentCode
     * @param array $colsByComp
     * @param array $scores
     * @param array $weights
     * @return array
     */
    public static function computeStudentGrade($studentCode, $colsByComp, $scores, $weights = []) {
        // Merge with standardized default weights
        $w = array_merge(self::DEFAULT_WEIGHTS, $weights);
        $val = self::validateWeights($w);

        $components = [
            'performance' => ['key' => 'performance_pct', 'weight' => floatval($w['performance_pct'])],
            'exam'        => ['key' => 'exam_pct',        'weight' => floatval($w['exam_pct'])],
            'written'     => ['key' => 'written_pct',     'weight' => floatval($w['written_pct'])], // Quiz
            'deportment'  => ['key' => 'deportment_pct',  'weight' => floatval($w['deportment_pct'])],
            'attendance'  => ['key' => 'attendance_pct',  'weight' => floatval($w['attendance_pct'])],
        ];

        $rawScores   = [];
        $totalItems  = [];
        $transmuted  = [];
        $weighted    = [];
        $hasAnyScore = false;
        $activeWeight = 0;

        // 1. Process standard assessment components (written/quiz, performance, exam)
        foreach (['written', 'performance', 'exam'] as $comp) {
            $cols = $colsByComp[$comp] ?? [];
            $regCols = array_filter($cols, fn($c) => empty($c['session_id']) && empty($c['is_f2f']));

            if (empty($regCols)) {
                $rawScores[$comp]  = null;
                $totalItems[$comp] = 0;
                $transmuted[$comp] = null;
                $weighted[$comp]   = null;
            } else {
                $activeWeight += $components[$comp]['weight'];
                $compRaw = 0;
                $compMax = 0;
                $compHas = false;

                foreach ($regCols as $col) {
                    $colId = $col['id'];
                    $colMax = floatval($col['max_score'] ?? 0);
                    $compMax += $colMax;

                    $sc = $scores[$colId][$studentCode] ?? null;
                    if ($sc !== null && $sc !== '') {
                        $cleanSc = max(0, min($colMax, floatval($sc)));
                        $compRaw += $cleanSc;
                        $compHas = true;
                        $hasAnyScore = true;
                    }
                }

                $rawScores[$comp]  = $compRaw;
                $totalItems[$comp] = $compMax;

                if ($compHas && $compMax > 0) {
                    $transmuted[$comp] = self::calculateTransmutedGrade($compRaw, $compMax, $w['base_grade'] ?? 50);
                    $weighted[$comp]   = self::calculateWeightedContribution($transmuted[$comp], $components[$comp]['weight']);
                } else {
                    $transmuted[$comp] = null;
                    $weighted[$comp]   = 0.00;
                }
            }
        }

        // 2. Process Deportment
        $depCols = $colsByComp['deportment'] ?? [];
        $regDepCols = array_filter($depCols, fn($c) => empty($c['session_id']) && empty($c['is_f2f']));

        if (empty($regDepCols)) {
            $rawScores['deportment']  = null;
            $totalItems['deportment'] = 0;
            $transmuted['deportment'] = null;
            $weighted['deportment']   = null;
        } else {
            $activeWeight += $components['deportment']['weight'];
            $depRaw = 0;
            $depMax = 0;
            $depHas = false;

            foreach ($regDepCols as $col) {
                $colId = $col['id'];
                $colMax = floatval($col['max_score'] ?? 10);
                $depMax += $colMax;

                $sc = $scores[$colId][$studentCode] ?? null;
                if ($sc !== null && $sc !== '') {
                    $cleanSc = max(0, min($colMax, floatval($sc)));
                    $depRaw += $cleanSc;
                    $depHas = true;
                    $hasAnyScore = true;
                }
            }

            $rawScores['deportment']  = $depRaw;
            $totalItems['deportment'] = $depMax;

            if ($depHas && $depMax > 0) {
                $transmuted['deportment'] = self::calculateTransmutedGrade($depRaw, $depMax, $w['base_grade'] ?? 50);
                $weighted['deportment']   = self::calculateWeightedContribution($transmuted['deportment'], $components['deportment']['weight']);
            } else {
                $transmuted['deportment'] = null;
                $weighted['deportment']   = 0.00;
            }
        }

        // 3. Process Attendance
        // Denominator includes all conducted attendance sessions in term (each session max = 2.00)
        $attCols = $colsByComp['attendance'] ?? [];

        if (empty($attCols)) {
            $rawScores['attendance']  = null;
            $totalItems['attendance'] = 0;
            $transmuted['attendance'] = null;
            $weighted['attendance']   = null;
        } else {
            $activeWeight += $components['attendance']['weight'];
            $attRaw = 0;
            $attMax = 0;
            $attHas = false;

            foreach ($attCols as $col) {
                $colId = $col['id'];
                $colMax = floatval($col['max_score'] ?? 2.00);
                $attMax += $colMax;

                $sc = $scores[$colId][$studentCode] ?? null;
                if ($sc !== null && $sc !== '') {
                    $cleanSc = max(0, min($colMax, floatval($sc)));
                    $attRaw += $cleanSc;
                    $attHas = true;
                    $hasAnyScore = true;
                }
            }

            $rawScores['attendance']  = $attRaw;
            $totalItems['attendance'] = $attMax;

            if ($attMax > 0) {
                // Attendance is calculated as actual attendance rate: (earned / max) * 100 (e.g. 0/10 = 0.00%, not base-50 transmuted)
                $attRate = round(($attRaw / $attMax) * 100, 2);
                $transmuted['attendance'] = $attRate;
                $weighted['attendance']   = self::calculateWeightedContribution($attRate, $components['attendance']['weight']);
            } else {
                $transmuted['attendance'] = null;
                $weighted['attendance']   = 0.00;
            }
        }

        // 4. Process Extra / Custom Components if any
        if (!empty($w['extra_weights'])) {
            $extras = is_array($w['extra_weights']) ? $w['extra_weights'] : json_decode($w['extra_weights'], true);
            if (is_array($extras)) {
                foreach ($extras as $ext) {
                    $cName = trim($ext['name'] ?? '');
                    if ($cName === '') continue;
                    $cKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $cName));
                    $cWeight = floatval($ext['pct'] ?? 0);
                    if ($cWeight <= 0) continue;

                    $cCols = $colsByComp[$cKey] ?? ($colsByComp[$cName] ?? []);
                    if (empty($cCols)) {
                        $rawScores[$cKey]  = null;
                        $totalItems[$cKey] = 0;
                        $transmuted[$cKey] = null;
                        $weighted[$cKey]   = null;
                    } else {
                        $activeWeight += $cWeight;
                        $cRaw = 0;
                        $cMax = 0;
                        $cHas = false;
                        foreach ($cCols as $col) {
                            $colId = $col['id'];
                            $colMax = floatval($col['max_score'] ?? 100);
                            $cMax += $colMax;

                            $sc = $scores[$colId][$studentCode] ?? null;
                            if ($sc !== null && $sc !== '') {
                                $cleanSc = max(0, min($colMax, floatval($sc)));
                                $cRaw += $cleanSc;
                                $cHas = true;
                                $hasAnyScore = true;
                            }
                        }
                        $rawScores[$cKey]  = $cRaw;
                        $totalItems[$cKey] = $cMax;
                        if ($cHas && $cMax > 0) {
                            $transmuted[$cKey] = self::calculateTransmutedGrade($cRaw, $cMax, $w['base_grade'] ?? 50);
                            $weighted[$cKey]   = self::calculateWeightedContribution($transmuted[$cKey], $cWeight);
                        } else {
                            $transmuted[$cKey] = null;
                            $weighted[$cKey]   = 0.00;
                        }
                    }
                }
            }
        }

        // 5. Calculate Final Grade
        $finalGrade = null;
        if ($hasAnyScore) {
            $sumWeighted = 0;
            foreach ($weighted as $wVal) {
                if ($wVal !== null) $sumWeighted += floatval($wVal);
            }

            if ($activeWeight > 0 && $activeWeight < 100) {
                // When only a subset of components have columns created, scale to active weight so students aren't penalized for uncreated categories
                $finalGrade = round(($sumWeighted / $activeWeight) * 100, 2);
            } else {
                $finalGrade = round($sumWeighted, 2);
            }
        }

        // Compatibility aliases for keys with _pct suffix
        foreach (['written', 'performance', 'exam', 'deportment', 'attendance'] as $k) {
            $rawScores[$k . '_pct']   = $rawScores[$k];
            $totalItems[$k . '_pct']  = $totalItems[$k];
            $transmuted[$k . '_pct']  = $transmuted[$k];
            $weighted[$k . '_pct']    = $weighted[$k];
        }

        return [
            'raw'           => $rawScores,
            'total_items'   => $totalItems,
            'transmuted'    => $transmuted,
            'components'    => $transmuted, // compatibility alias for pages reading components
            'weighted'      => $weighted,
            'final'         => $finalGrade,
            'active_weight' => $activeWeight,
            'weights'       => $w,
            'validation'    => $val
        ];
    }
}
