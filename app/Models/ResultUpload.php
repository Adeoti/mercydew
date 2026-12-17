<?php

namespace App\Models;

use App\Models\User;
use App\Models\ResultRoot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ResultUpload extends Model
{
    //

    public function resultRoot()
    {
        return $this->belongsTo(ResultRoot::class);
    }
    public function class()
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class, 'subject_id');
    }


    protected $fillable = [
        'result_root_id',
        'file_path',
        'card_items',
        'subject_id',
        'class_id',
        'entry_type',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'card_items' => 'array',
        'file_path' => 'array'
    ];



    protected static function booted()
    {
        static::saved(function (ResultUpload $record) {
            $record->processCsvFile();
        });
    }


    /**
     * Lowest score for a subject, ignoring zero scores.
     * A 0 means the student has no score in the subject, so it must never
     * be reported as the "lowest". Falls back to 0 only if nobody has a score.
     */
    public static function lowestPositive(array $totals)
    {
        $positive = array_filter($totals, fn ($score) => is_numeric($score) && $score > 0);

        return count($positive) > 0 ? min($positive) : 0;
    }

    /**
     * True if the student has at least one non-zero score in the given subjects
     * (each subject being the array built in the report card views).
     */
    public static function studentHasAnyScore(array $subjects): bool
    {
        foreach ($subjects as $subject) {
            if (is_numeric($subject['total'] ?? null) && $subject['total'] > 0) {
                return true;
            }
            foreach (($subject['scores'] ?? []) as $value) {
                if (is_numeric($value) && (float) $value > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Decoded card_items with the "lowest" value recalculated on the fly.
     * This also corrects results that were saved earlier with a lowest of 0.
     */
    public function getFixedCardItems(): array
    {
        $items = is_array($this->card_items)
            ? $this->card_items
            : json_decode($this->card_items, true);

        if (!is_array($items) || empty($items)) {
            return [];
        }

        $totals = [];
        foreach ($items as $studentId => $result) {
            $totals[$studentId] = $result['total'] ?? 0;
        }

        $lowest = self::lowestPositive($totals);

        foreach ($items as $studentId => $result) {
            $items[$studentId]['lowest'] = $lowest;
        }

        return $items;
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function processCsvFile()
    {
        // Ensure there's a file path before processing
        if (!$this->file_path) {
            return;
        }

        // Path to the CSV file
        $csvPath = Storage::disk('public')->path($this->file_path);
        Log::info($csvPath);

        // Retrieve the grading system based on the result_root_id
        $gradingSystem = ResultRoot::find($this->result_root_id)?->gradingSystem;
        if (!$gradingSystem) {
            Log::error("No grading system found for result_root_id: " . $this->result_root_id);
            return;
        }

        // Now you can directly use the grading_system property as it is already decoded
        $gradingSystem = $gradingSystem->grading_system;

        // Initialize an array to hold the processed data
        $processedData = [];
        $totalScores = []; // Array to store total scores for calculating highest, lowest, and average

        // Open and read the CSV file
        if (($handle = fopen($csvPath, 'r')) !== false) {
            // Read header row for column labels
            $headers = fgetcsv($handle);

            // Process each row in the CSV
            while (($data = fgetcsv($handle)) !== false) {
                // Map the data to headers
                $row = array_combine($headers, $data);

                // Extract Student ID
                $studentId = $row['Student_ID'];
                unset($row['Student_ID']); // Remove Student_ID from the score columns

                // Calculate total score
                $totalScore = array_sum(array_map('intval', $row));

                // Store total score for average, highest, and lowest calculations
                $totalScores[$studentId] = $totalScore;

                // Determine the grade and remark based on the total score
                $gradingInfo = $this->getGradeFromScore($totalScore, $gradingSystem);

                // Structure the student data with the new columns
                $processedData[$studentId] = [
                    'scores' => $row,
                    'total' => $totalScore,
                    'grade' => $gradingInfo['grade'],
                    'remark' => $gradingInfo['remark'],
                    'average' => '', // Placeholder for average score
                    'highest' => '', // Placeholder for highest score
                    'lowest' => '',  // Placeholder for lowest score
                    'position' => '', // Placeholder for position
                ];
            }
            fclose($handle);
        }

        // Calculate average, highest, and lowest scores
        $averageScore = $this->calculateAverage($totalScores);
        $highestScoreStudent = array_search(max($totalScores), $totalScores);
        // Lowest ignores zero scores (a 0 means no score in this subject)
        $lowestScore = self::lowestPositive($totalScores);



        // Sort scores in descending order for ranking
        arsort($totalScores); // Keep keys for mapping back to students

        // Assign positions
        $rank = 1;
        $previousScore = null;
        $positionMapping = [];
        foreach ($totalScores as $studentId => $score) {
            if ($score !== $previousScore) {
                $positionMapping[$studentId] = $rank; // New rank for different score
            } else {
                $positionMapping[$studentId] = $rank - 1; // Same rank for ties
            }
            $previousScore = $score;
            $rank++;
        }

        // Set the highest, lowest, and average values in the processed data
        foreach ($processedData as $studentId => &$studentData) {
            $studentData['average'] = $averageScore;
            $studentData['highest'] = $processedData[$highestScoreStudent]['total'];
            $studentData['lowest'] = $lowestScore;

            $studentData['position'] = $this->getPositionSuffix($positionMapping[$studentId]);
        }

        // Save the JSON structure to card_items
        // We will now encode it as a properly formatted JSON
        $this->card_items = json_encode($processedData, JSON_PRETTY_PRINT);
        $this->saveQuietly(); // Save without triggering the saved event again
    }

    public function calculateAverage($totalScores)
    {
        // Calculate the average score
        $sum = array_sum($totalScores);
        $count = count($totalScores);

        // Avoid division by zero
        if ($count === 0) {
            return 0;
        }

        return round($sum / $count, 2); // Round to 2 decimal places
    }

    public function getGradeFromScore($score, $gradingSystem)
    {
        // Loop through the grading system and find the corresponding grade and remark
        foreach ($gradingSystem as $gradeRule) {
            if ($score >= $gradeRule['min_score'] && $score <= $gradeRule['max_score']) {
                return [
                    'grade' => $gradeRule['grade'],
                    'remark' => $gradeRule['remark'],
                ];
            }
        }

        // If no grade matches, return a default grade and remark
        return [
            'grade' => 'F',
            'remark' => 'Failed',
        ];
    }


    public function getPositionSuffix($position)
    {
        // Return the position with the correct ordinal suffix
        $suffix = 'th';
        if (!in_array(($position % 100), [11, 12, 13])) {
            switch ($position % 10) {
                case 1:
                    $suffix = 'st';
                    break;
                case 2:
                    $suffix = 'nd';
                    break;
                case 3:
                    $suffix = 'rd';
                    break;
            }
        }
        return $position . $suffix;
    }
}
