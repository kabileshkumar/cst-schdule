<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Http\Request;

class RosterController extends Controller
{
    private $coreShifts = [
        'day' => '08:00 AM – 06:00 PM',
        'evening' => '06:00 PM – 04:00 AM',
        'night' => '10:00 PM – 08:00 AM'
    ];

    /**
     * Display the roster generation form
     */
    public function index()
    {
        return view('roster.index');
    }

    /**
     * Generate roster for specified month/year
     */
    public function generateRoster(Request $request)
    {
        $request->validate([
            'year' => 'required|integer|min:2024|max:2030',
            'month' => 'required|integer|min:1|max:12'
        ]);

        $year = $request->input('year');
        $month = $request->input('month');

        try {
            $rosterData = $this->generateRosterData($year, $month);
            
            // Save to database
            $roster = $this->saveRoster($rosterData);
            
            return view('roster.schedule', compact('rosterData', 'roster'));
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Generate roster for specified month/year
     */
    public function generateRosterData(int $year, int $month): array
    {
        $employees = Employee::where('is_active', true)->get();
        
        if ($employees->isEmpty()) {
            throw new \Exception('No active employees found');
        }

        $startDate = Carbon::createFromDate($year, $month, 1);
        $endDate = $startDate->copy()->endOfMonth();
        
        $holidays = Holiday::whereBetween('holiday_date', [$startDate, $endDate])
            ->pluck('holiday_name', 'holiday_date')
            ->toArray();

        $daysInMonth = $startDate->daysInMonth;
        $rosterMatrix = $this->initializeRosterMatrix($employees, $year, $month, $daysInMonth);

        // Step 1: Allocate exactly 6 weekoffs per employee
        $this->allocateWeekoffs($rosterMatrix, $employees, $startDate, $holidays);

        // Step 2: Ensure daily coverage of 3 core shifts
        $this->ensureDailyCoverage($rosterMatrix, $employees);

        // Step 3: Validate and enforce constraints
        $this->validateConstraints($rosterMatrix, $employees);

        return [
            'roster_matrix' => $rosterMatrix,
            'employees' => $employees,
            'year' => $year,
            'month' => $month
        ];
    }

    /**
     * Initialize roster matrix with default shifts
     */
    private function initializeRosterMatrix($employees, int $year, int $month, int $daysInMonth): array
    {
        $rosterMatrix = [];
        
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $date = Carbon::createFromDate($year, $month, $d);
            $row = [
                'date' => $date->format('d/m/Y'),
                'day' => $date->format('l'),
                'employees' => []
            ];

            foreach ($employees as $emp) {
                // Subalakshmi always gets day shift when working
                $assigned = $this->isSubalakshmi($emp) ? $this->coreShifts['day'] : $emp->shift_timing;
                
                $row['employees'][$emp->id] = [
                    'name' => $emp->name,
                    'assigned' => $assigned,
                    'is_weekoff' => false,
                    'is_covering' => false,
                ];
            }
            
            $rosterMatrix[] = $row;
        }
        
        return $rosterMatrix;
    }

    /**
     * Allocate exactly 6 weekoffs per employee per month using controlled rotation
     */
    private function allocateWeekoffs(array &$rosterMatrix, $employees, Carbon $startDate, array $holidays): void
    {
        $daysInMonth = count($rosterMatrix);
        $totalEmployees = count($employees);
        $employeesList = $employees->values();

        // Initialize weekoff counter for each employee
        $weekoffCount = array_fill(0, $totalEmployees, 0);
        $targetWeekoffs = 6;

        // Strategy: Distribute weekoffs day by day, ensuring max 1-2 per day and exactly 6 per person
        for ($dayIndex = 0; $dayIndex < $daysInMonth; $dayIndex++) {
            $dateYmd = Carbon::createFromFormat('d/m/Y', $rosterMatrix[$dayIndex]['date'])->format('Y-m-d');
            
            // Everyone works on holidays - no weekoffs
            if (isset($holidays[$dateYmd])) {
                continue;
            }

            $weekoffsToday = 0;
            $maxWeekoffsPerDay = 1; // Start with max 1 per day to control distribution

            // Find employees who need more weekoffs and can take one today
            $candidates = [];
            foreach ($employeesList as $empIndex => $employee) {
                if ($weekoffCount[$empIndex] < $targetWeekoffs) {
                    // Check if this employee can take weekoff today
                    if (!$this->wouldCreateExcessiveConsecutiveWeekoffs($rosterMatrix, $employee->id, $dayIndex)) {
                        $candidates[] = [
                            'index' => $empIndex,
                            'employee' => $employee,
                            'current_offs' => $weekoffCount[$empIndex],
                            'priority' => $this->calculateWeekoffPriority($rosterMatrix, $dayIndex, $empIndex)
                        ];
                    }
                }
            }

            // Sort candidates by priority (those who need weekoffs most urgently)
            usort($candidates, function($a, $b) {
                return $a['current_offs'] - $b['current_offs'] ?: $b['priority'] - $a['priority'];
            });

            // Assign weekoffs up to daily limit
            foreach ($candidates as $candidate) {
                if ($weekoffsToday >= $maxWeekoffsPerDay) break;
                
                $empIndex = $candidate['index'];
                $employee = $candidate['employee'];
                
                $rosterMatrix[$dayIndex]['employees'][$employee->id]['is_weekoff'] = true;
                $rosterMatrix[$dayIndex]['employees'][$employee->id]['assigned'] = 'WEEKOFF';
                $weekoffCount[$empIndex]++;
                $weekoffsToday++;
            }
        }

        // Final adjustment: Ensure exactly 6 weekoffs per employee
        foreach ($employeesList as $empIndex => $employee) {
            $currentWeekoffs = $weekoffCount[$empIndex];
            
            if ($currentWeekoffs < $targetWeekoffs) {
                $this->addWeekoffsToReachTarget($rosterMatrix, $employee, $targetWeekoffs - $currentWeekoffs, $holidays);
            } elseif ($currentWeekoffs > $targetWeekoffs) {
                $this->removeExcessWeekoffsStrict($rosterMatrix, $employee, $currentWeekoffs - $targetWeekoffs);
            }
        }
    }

    /**
     * Calculate priority for weekoff assignment (higher = more priority)
     */
    private function calculateWeekoffPriority(array $rosterMatrix, int $dayIndex, int $empIndex): int
    {
        $priority = 0;
        
        // Higher priority for Sundays
        if ($rosterMatrix[$dayIndex]['day'] === 'Sunday') {
            $priority += 10;
        }
        
        // Higher priority if employee has been working many consecutive days
        $consecutiveWork = 0;
        for ($i = $dayIndex - 1; $i >= 0; $i--) {
            $empData = array_values($rosterMatrix[$i]['employees'])[$empIndex] ?? null;
            if ($empData && !$empData['is_weekoff']) {
                $consecutiveWork++;
            } else {
                break;
            }
        }
        
        $priority += min($consecutiveWork, 5); // Cap at 5 for priority calculation
        
        return $priority;
    }

    /**
     * Remove excess weekoffs strictly - remove exactly the specified number
     */
    private function removeExcessWeekoffsStrict(array &$rosterMatrix, $employee, int $toRemove): void
    {
        $weekoffDays = [];
        
        // Find all weekoff days
        foreach ($rosterMatrix as $dayIndex => $dayData) {
            if ($dayData['employees'][$employee->id]['is_weekoff']) {
                $weekoffDays[] = [
                    'index' => $dayIndex,
                    'day' => $dayData['day'],
                    'is_sunday' => $dayData['day'] === 'Sunday'
                ];
            }
        }
        
        // Sort to remove non-Sundays first
        usort($weekoffDays, function($a, $b) {
            if ($a['is_sunday'] && !$b['is_sunday']) return 1;
            if (!$a['is_sunday'] && $b['is_sunday']) return -1;
            return 0;
        });
        
        // Remove exactly the required number
        for ($i = 0; $i < $toRemove && $i < count($weekoffDays); $i++) {
            $dayIndex = $weekoffDays[$i]['index'];
            $rosterMatrix[$dayIndex]['employees'][$employee->id]['is_weekoff'] = false;
            $rosterMatrix[$dayIndex]['employees'][$employee->id]['assigned'] = $this->isSubalakshmi($employee) ? $this->coreShifts['day'] : $employee->shift_timing;
            $rosterMatrix[$dayIndex]['employees'][$employee->id]['is_covering'] = false;
        }
    }

    /**
     * Add weekoffs to reach target count with strict daily limits
     */
    private function addWeekoffsToReachTarget(array &$rosterMatrix, $employee, int $needed, array $holidays): void
    {
        $daysInMonth = count($rosterMatrix);
        $added = 0;
        
        for ($attempt = 0; $attempt < $needed; $attempt++) {
            $bestDay = null;
            $bestScore = -1;
            
            // Find the best day to add a weekoff
            foreach ($rosterMatrix as $dayIndex => $dayData) {
                $dateYmd = Carbon::createFromFormat('d/m/Y', $dayData['date'])->format('Y-m-d');
                if (isset($holidays[$dateYmd])) continue; // Skip holidays
                if ($dayData['employees'][$employee->id]['is_weekoff']) continue; // Already off
                if ($this->wouldCreateExcessiveConsecutiveWeekoffs($rosterMatrix, $employee->id, $dayIndex)) continue;
                
                // Count current weekoffs on this day
                $dayWeekoffs = 0;
                foreach ($dayData['employees'] as $empData) {
                    if ($empData['is_weekoff']) $dayWeekoffs++;
                }
                
                // Ensure at least 3 people remain working
                $totalEmployees = count($dayData['employees']);
                $workingCount = $totalEmployees - $dayWeekoffs;
                if ($workingCount <= 3) continue;
                
                // Score: prefer days with fewer weekoffs, and Sundays
                $score = (10 - $dayWeekoffs) + ($dayData['day'] === 'Sunday' ? 5 : 0);
                
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestDay = $dayIndex;
                }
            }
            
            if ($bestDay !== null) {
                $rosterMatrix[$bestDay]['employees'][$employee->id]['is_weekoff'] = true;
                $rosterMatrix[$bestDay]['employees'][$employee->id]['assigned'] = 'WEEKOFF';
                $rosterMatrix[$bestDay]['employees'][$employee->id]['is_covering'] = false;
                $added++;
            } else {
                break; // Can't add more without violating constraints
            }
        }
    }

    /**
     * Check if assigning weekoff would create >2 consecutive weekoffs
     */
    private function wouldCreateExcessiveConsecutiveWeekoffs(array &$rosterMatrix, int $empId, int $dayIndex): bool
    {
        $consecutive = 1; // Including the day we're about to assign
        
        // Check backwards
        for ($i = $dayIndex - 1; $i >= 0; $i--) {
            if ($rosterMatrix[$i]['employees'][$empId]['is_weekoff']) {
                $consecutive++;
            } else {
                break;
            }
        }
        
        // Check forwards
        for ($i = $dayIndex + 1; $i < count($rosterMatrix); $i++) {
            if ($rosterMatrix[$i]['employees'][$empId]['is_weekoff']) {
                $consecutive++;
            } else {
                break;
            }
        }
        
        return $consecutive > 2;
    }

    /**
     * Ensure daily coverage of 3 core shifts with balanced coverage assignment
     */
    private function ensureDailyCoverage(array &$rosterMatrix, $employees): void
    {
        // Track coverage count for each employee to distribute fairly
        $coverageCount = [];
        foreach ($employees as $employee) {
            $coverageCount[$employee->id] = 0;
        }

        foreach ($rosterMatrix as &$dayData) {
            $workingEmployees = [];
            $shiftCoverage = [];

            // Analyze current coverage
            foreach ($dayData['employees'] as $empId => $empData) {
                if (!$empData['is_weekoff']) {
                    $workingEmployees[] = $empId;
                    $shift = $this->getBaseShift($empData['assigned']);
                    if (in_array($shift, $this->coreShifts)) {
                        $shiftCoverage[$shift][] = $empId;
                    }
                }
            }

            // Special rule: If Subalakshmi is off, ONLY Nethaji covers day shift
            $subalakshmi = $employees->firstWhere('name', 'Subalakshmi');
            $nethaji = $employees->firstWhere('name', 'Nethaji');
            
            if ($subalakshmi && $nethaji && 
                $dayData['employees'][$subalakshmi->id]['is_weekoff'] && 
                !$dayData['employees'][$nethaji->id]['is_weekoff']) {
                
                $dayData['employees'][$nethaji->id]['assigned'] = $this->coreShifts['day'] . ' (Covering)';
                $dayData['employees'][$nethaji->id]['is_covering'] = true;
                $shiftCoverage[$this->coreShifts['day']][] = $nethaji->id;
                $coverageCount[$nethaji->id]++;
            }

            // Ensure each core shift is covered using balanced assignment
            foreach ($this->coreShifts as $shiftName => $shiftTime) {
                if (empty($shiftCoverage[$shiftTime])) {
                    // Find best candidate for coverage (exclude Subalakshmi, prefer least covering)
                    $candidates = [];
                    foreach ($workingEmployees as $empId) {
                        $employee = $employees->find($empId);
                        if ($this->isSubalakshmi($employee)) continue; // Never use Subalakshmi for coverage
                        
                        // For day shift, only use Nethaji if Subalakshmi is off (handled above)
                        if ($shiftName === 'day' && $employee->name !== 'Nethaji') continue;
                        
                        $candidates[] = [
                            'id' => $empId,
                            'employee' => $employee,
                            'coverage_count' => $coverageCount[$empId],
                            'is_fixed' => $employee->is_fixed ?? false
                        ];
                    }

                    // Sort candidates: prefer non-fixed, then least coverage count
                    usort($candidates, function($a, $b) {
                        if ($a['is_fixed'] != $b['is_fixed']) {
                            return $a['is_fixed'] ? 1 : -1;
                        }
                        return $a['coverage_count'] - $b['coverage_count'];
                    });

                    if (!empty($candidates)) {
                        $chosen = $candidates[0];
                        $empId = $chosen['id'];
                        $dayData['employees'][$empId]['assigned'] = $shiftTime . ' (Covering)';
                        $dayData['employees'][$empId]['is_covering'] = true;
                        $shiftCoverage[$shiftTime][] = $empId;
                        $coverageCount[$empId]++;
                    }
                }

                // Cap evening shift at 2 people - redistribute excess to other shifts
                if ($shiftName === 'evening' && count($shiftCoverage[$shiftTime] ?? []) > 2) {
                    $excess = array_slice($shiftCoverage[$shiftTime], 2);
                    foreach ($excess as $empId) {
                        $employee = $employees->find($empId);
                        if ($this->isSubalakshmi($employee)) continue;
                        
                        // Move to night shift if uncovered, else day shift (but day only for Nethaji)
                        $targetShift = null;
                        if (empty($shiftCoverage[$this->coreShifts['night']])) {
                            $targetShift = $this->coreShifts['night'];
                        } elseif (empty($shiftCoverage[$this->coreShifts['day']]) && $employee->name === 'Nethaji') {
                            $targetShift = $this->coreShifts['day'];
                        }
                        
                        if ($targetShift) {
                            $dayData['employees'][$empId]['assigned'] = $targetShift . ' (Covering)';
                            $dayData['employees'][$empId]['is_covering'] = true;
                            
                            // Update coverage tracking
                            $shiftCoverage[$shiftTime] = array_diff($shiftCoverage[$shiftTime], [$empId]);
                            $shiftCoverage[$targetShift][] = $empId;
                        }
                        break;
                    }
                }
            }
        }
    }

    /**
     * Validate and enforce all constraints
     */
    private function validateConstraints(array &$rosterMatrix, $employees): void
    {
        foreach ($employees as $employee) {
            // Ensure exactly 6 weekoffs
            $this->enforceExactWeekoffCount($rosterMatrix, $employee, 6);
            
            // Enforce streak constraints: max 2 consecutive weekoffs, max 5 consecutive work days
            $this->enforceStreakConstraints($rosterMatrix, $employee);
            
            // Ensure at least 1 weekoff per 7-day rolling window
            $this->enforceWeeklyMinimum($rosterMatrix, $employee);
        }
    }

    /**
     * Enforce exactly N weekoffs per employee
     */
    private function enforceExactWeekoffCount(array &$rosterMatrix, $employee, int $targetCount): void
    {
        $currentWeekoffs = 0;
        $weekoffDays = [];
        
        foreach ($rosterMatrix as $index => $dayData) {
            if ($dayData['employees'][$employee->id]['is_weekoff']) {
                $currentWeekoffs++;
                $weekoffDays[] = $index;
            }
        }
        
        if ($currentWeekoffs > $targetCount) {
            // Remove excess weekoffs (prefer non-Sundays)
            $toRemove = $currentWeekoffs - $targetCount;
            foreach ($weekoffDays as $dayIndex) {
                if ($toRemove <= 0) break;
                if ($rosterMatrix[$dayIndex]['day'] !== 'Sunday') {
                    $rosterMatrix[$dayIndex]['employees'][$employee->id]['is_weekoff'] = false;
                    $rosterMatrix[$dayIndex]['employees'][$employee->id]['assigned'] = $this->isSubalakshmi($employee) ? $this->coreShifts['day'] : $employee->shift_timing;
                    $toRemove--;
                }
            }
        } elseif ($currentWeekoffs < $targetCount) {
            // Add weekoffs where possible
            $toAdd = $targetCount - $currentWeekoffs;
            foreach ($rosterMatrix as $index => &$dayData) {
                if ($toAdd <= 0) break;
                if (!$dayData['employees'][$employee->id]['is_weekoff'] && 
                    $dayData['day'] !== 'Sunday' && 
                    !$this->wouldCreateExcessiveConsecutiveWeekoffs($rosterMatrix, $employee->id, $index)) {
                    
                    $dayData['employees'][$employee->id]['is_weekoff'] = true;
                    $dayData['employees'][$employee->id]['assigned'] = 'WEEKOFF';
                    $toAdd--;
                }
            }
        }
    }

    /**
     * Enforce streak constraints
     */
    private function enforceStreakConstraints(array &$rosterMatrix, $employee): void
    {
        $consecutiveWork = 0;
        $consecutiveOff = 0;
        
        foreach ($rosterMatrix as $index => &$dayData) {
            $isOff = $dayData['employees'][$employee->id]['is_weekoff'];
            
            if ($isOff) {
                $consecutiveOff++;
                $consecutiveWork = 0;
                
                // Break excessive off streaks (>2)
                if ($consecutiveOff > 2) {
                    $dayData['employees'][$employee->id]['is_weekoff'] = false;
                    $dayData['employees'][$employee->id]['assigned'] = $this->isSubalakshmi($employee) ? $this->coreShifts['day'] : $employee->shift_timing;
                    $consecutiveOff = 0;
                    $consecutiveWork = 1;
                }
            } else {
                $consecutiveWork++;
                $consecutiveOff = 0;
                
                // Break excessive work streaks (>5)
                if ($consecutiveWork > 5 && $dayData['day'] !== 'Sunday') {
                    $dayData['employees'][$employee->id]['is_weekoff'] = true;
                    $dayData['employees'][$employee->id]['assigned'] = 'WEEKOFF';
                    $consecutiveWork = 0;
                    $consecutiveOff = 1;
                }
            }
        }
    }

    /**
     * Ensure at least 1 weekoff per 7-day rolling window
     */
    private function enforceWeeklyMinimum(array &$rosterMatrix, $employee): void
    {
        $daysInMonth = count($rosterMatrix);
        
        for ($start = 0; $start <= $daysInMonth - 7; $start++) {
            $hasWeekoff = false;
            
            for ($i = $start; $i < $start + 7; $i++) {
                if ($rosterMatrix[$i]['employees'][$employee->id]['is_weekoff']) {
                    $hasWeekoff = true;
                    break;
                }
            }
            
            if (!$hasWeekoff) {
                // Force a weekoff in this window (prefer middle days, avoid Sundays)
                for ($i = $start + 1; $i < $start + 6; $i++) {
                    if ($rosterMatrix[$i]['day'] !== 'Sunday' && 
                        !$rosterMatrix[$i]['employees'][$employee->id]['is_weekoff']) {
                        
                        $rosterMatrix[$i]['employees'][$employee->id]['is_weekoff'] = true;
                        $rosterMatrix[$i]['employees'][$employee->id]['assigned'] = 'WEEKOFF';
                        break;
                    }
                }
            }
        }
    }

    /**
     * Helper methods
     */
    private function isSubalakshmi($employee): bool
    {
        return $employee && strtolower($employee->name) === 'subalakshmi';
    }

    private function getBaseShift($assigned): string
    {
        $pos = strpos($assigned, ' (');
        return $pos !== false ? substr($assigned, 0, $pos) : $assigned;
    }

    /**
     * Save roster to database
     */
    public function saveRoster(array $rosterData): Roster
    {
        $roster = Roster::create([
            'roster_date' => Carbon::createFromDate($rosterData['year'], $rosterData['month'], 1),
            'month' => $rosterData['month'],
            'year' => $rosterData['year'],
            'schedule_data' => $rosterData['roster_matrix']
        ]);

        foreach ($rosterData['roster_matrix'] as $dayData) {
            $workDate = Carbon::createFromFormat('d/m/Y', $dayData['date']);
            
            foreach ($dayData['employees'] as $empId => $empData) {
                RosterEntry::create([
                    'roster_id' => $roster->id,
                    'employee_id' => $empId,
                    'work_date' => $workDate,
                    'day_name' => $dayData['day'],
                    'assigned_shift' => $empData['assigned'],
                    'is_weekoff' => $empData['is_weekoff'],
                    'is_covering' => $empData['is_covering']
                ]);
            }
        }

        return $roster;
    }
}
