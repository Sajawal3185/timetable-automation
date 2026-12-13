<?php

namespace App\Services;

use App\Models\Course;
use App\Models\MakeupClass;
use App\Models\Room;
use App\Models\Section;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Support\Fmt;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Finds free makeup slots (backend/app/services/makeup_solver.py): every start
 * time where the teacher and the section are both free, with the rooms that
 * fit and are free then. The preferred room comes first if free, then the
 * smallest room that fits. A slot that leaves the section a long gap that day
 * is still offered, with a warning.
 *
 * Times follow the section's shift (PHP; 6 Dec): a morning section's day is
 * 08:00-13:20 with periods at 08:00, 08:55, ..., an evening one's 15:15-19:10.
 * shiftHours() reads them from the timetable, so a makeup starts at a real
 * period and ends by the shift's last class. With nothing to read from, the
 * old fixed times below are used.
 *
 * Not final, and used through the container (app(MakeupSolver::class)), so a
 * test can replace activeSlots() to act out two bookings racing.
 */
class MakeupSolver
{
    public const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    /** Fallback start times, 08:00 to 15:00, when the timetable says nothing about the section's shift. */
    public const CANDIDATE_STARTS = [
        '08:00', '08:30', '09:00', '09:30', '10:00', '10:30', '10:45', '11:00',
        '11:30', '11:40', '12:00', '12:30', '13:00', '13:30', '14:00', '14:30', '15:00',
    ];

    public const CAMPUS_CLOSE = '16:30:00';

    /**
     * Everything that takes a teacher, room or section: the term's timetable
     * entries and every scheduled makeup class (makeups have no term).
     *
     * @return list<array>
     */
    public function activeSlots(string $term): array
    {
        $slots = [];
        foreach (TimetableEntry::where('term', $term)->orderBy('id')->get() as $e) {
            $slots[] = [
                'day' => $e->day_of_week, 'start' => Fmt::time($e->start_time), 'end' => Fmt::time($e->end_time),
                'section_id' => $e->section_id, 'course_id' => $e->course_id, 'teacher_id' => $e->teacher_id,
                'room_id' => $e->room_id, 'elective_group' => $e->elective_group, 'group_label' => $e->group_label ?? '',
                'entry_id' => $e->id, 'entry_type' => 'timetable',
            ];
        }
        foreach (MakeupClass::where('status', 'scheduled')->orderBy('id')->get() as $m) {
            $slots[] = [
                'day' => $m->day_of_week, 'start' => Fmt::time($m->start_time), 'end' => Fmt::time($m->end_time),
                'section_id' => $m->section_id, 'course_id' => $m->course_id, 'teacher_id' => $m->teacher_id,
                'room_id' => $m->room_id, 'entry_id' => $m->id, 'entry_type' => 'makeup',
            ];
        }

        return $slots;
    }

    /**
     * The hours a makeup may use for this section: its shift's, read from the
     * timetable. The shift is the department's sections with the same shift in
     * their name ("...-Mor", "...-Eve", or none) whose classes overlap this
     * section's own hours (so an untagged morning section and an untagged
     * evening one never mix). Their class start times are the periods offered;
     * the latest end closes the day. Makeups don't count: they may be odd times.
     *
     * @param  list<array>  $existing  activeSlots()
     * @return array{starts: list<string>, close: string} starts "HH:MM", close "HH:MM:SS"
     */
    public function shiftHours(Section $section, array $existing): array
    {
        $bySection = [];
        foreach ($existing as $s) {
            if ($s['entry_type'] === 'timetable') {
                $bySection[$s['section_id']][] = $s;
            }
        }
        $span = fn (array $list) => [min(array_column($list, 'start')), max(array_column($list, 'end'))];
        $own = isset($bySection[$section->id]) ? $span($bySection[$section->id]) : null;
        $tag = self::shiftTag($section->name);

        $classes = [];
        foreach (Section::where('department_id', $section->department_id)->get(['id', 'name']) as $peer) {
            if (! isset($bySection[$peer->id]) || self::shiftTag($peer->name) !== $tag) {
                continue;
            }
            [$from, $to] = $span($bySection[$peer->id]);
            if ($own !== null && ($to <= $own[0] || $from >= $own[1])) {
                continue;   // another shift's hours
            }
            array_push($classes, ...$bySection[$peer->id]);
        }
        if ($classes === []) {
            return ['starts' => self::CANDIDATE_STARTS, 'close' => self::CAMPUS_CLOSE];
        }
        // A start only one class uses, in a shift with plenty of classes, is a one-off
        // (staging: one 09:45 among fifty 09:50s), not a period of its own.
        $uses = array_count_values(array_map(fn ($s) => substr($s['start'], 0, 5), $classes));
        $starts = array_keys(count($classes) >= 20 ? array_filter($uses, fn ($n) => $n > 1) : $uses);
        sort($starts);

        return ['starts' => $starts, 'close' => max(array_column($classes, 'end'))];
    }

    /** "mor", "eve" or "aft" from a section name ("BSSE - B35 V-A-Mor"), null when it says none. */
    private static function shiftTag(string $name): ?string
    {
        return preg_match('/(?:^|[^a-z])(mor|eve|aft)/i', $name, $m) ? strtolower($m[1]) : null;
    }

    /** Why no room fits the section at all (find() found none before looking at times). */
    private static function noRoomReason(Collection $usable, Section $section, Course $course): string
    {
        $kind = $course->is_lab ? 'lab' : 'lecture';
        $ofKind = $usable->filter(fn (Room $r) => (strtolower($r->room_type ?: 'lecture') === 'lab') === (bool) $course->is_lab);
        if ($ofKind->isEmpty()) {
            return "{$course->code} needs a $kind room, and there is none that {$section->name}'s department can use. "
                .'Add one on the Department page (Rooms).';
        }
        if ($ofKind->every(fn (Room $r) => $r->capacity === null)) {
            return "None of the {$ofKind->count()} {$kind} rooms {$section->name}'s department can use has a capacity yet. "
                .'Set their seats on the Department page (Rooms).';
        }

        return "No $kind room that {$section->name}'s department can use has {$section->student_count} seats or more "
            ."(the section's student count). Check the student count, or add a bigger room.";
    }

    /**
     * MakeupSlotSuggestionOut rows (schemas/makeup.py).
     *
     * @param  list<string>  $days
     * @return list<array>
     *
     * @throws InvalidArgumentException a missing section/teacher/course or an unknown section size (the API answers 422)
     */
    public function find(int $sectionId, int $teacherId, int $courseId, int $durationMinutes,
        ?int $preferredRoomId = null, array $days = self::WEEKDAYS, string $term = 'Fall 2026'): array
    {
        $section = Section::find($sectionId) ?? throw new InvalidArgumentException('Section not found');
        Teacher::find($teacherId) ?? throw new InvalidArgumentException('Teacher not found');
        $course = Course::find($courseId) ?? throw new InvalidArgumentException('Course not found');
        if ($section->student_count === null) {
            // A section made by a timetable upload has no size: the file doesn't say it.
            throw new InvalidArgumentException("{$section->name} has no student count yet, so no room can be checked for size. "
                .'Set it on the Department page (Sections), or upload a sections list with a students column.');
        }

        // Rooms that fit: the section's department's or shared, known capacity, enough
        // seats, lab for a lab course and only then.
        $usable = Room::usableBy($section->department_id)->orderBy('capacity')->orderBy('name')->get();
        $rooms = $usable->filter(fn (Room $r) => SchedulerRules::roomSuitability(
            $section->student_count, $r->capacity, $course->is_lab, $r->room_type) === [])->values();
        if ($rooms->isEmpty()) {
            // Without a reason the page would say "0 free slots", which reads as "the week is full".
            throw new InvalidArgumentException(self::noRoomReason($usable, $section, $course));
        }

        $existing = $this->activeSlots($term);
        ['starts' => $starts, 'close' => $close] = $this->shiftHours($section, $existing);
        $suggestions = [];
        foreach ($days as $day) {
            $sectionDay = array_values(array_filter($existing, fn ($s) => $s['day'] === $day && $s['section_id'] === $sectionId));
            foreach ($starts as $start) {
                $endMinutes = SchedulerRules::minutes($start) + $durationMinutes;
                $end = sprintf('%02d:%02d:00', intdiv($endMinutes, 60), $endMinutes % 60);
                if ($endMinutes >= 24 * 60 || $end > $close) {
                    continue;
                }

                // 1. Teacher and section free?
                $probe = ['day' => $day, 'start' => "$start:00", 'end' => $end,
                    'section_id' => $sectionId, 'course_id' => $courseId, 'teacher_id' => $teacherId];
                if (SchedulerRules::hardClashes($probe, $existing) !== []) {
                    continue;
                }

                // 2. Which of the fitting rooms are free then?
                $free = [];
                foreach ($rooms as $room) {
                    if (SchedulerRules::hardClashes([...$probe, 'room_id' => $room->id], $existing) === []) {
                        $free[] = [
                            'room_id' => $room->id, 'room_name' => $room->name, 'capacity' => $room->capacity ?? 0,
                            'room_type' => $room->room_type, 'building' => $room->building,
                            'is_preferred' => $room->id === $preferredRoomId,
                        ];
                    }
                }
                if ($free === []) {
                    continue;
                }
                usort($free, fn ($a, $b) => [! $a['is_preferred'], $a['capacity'], $a['room_name']]
                    <=> [! $b['is_preferred'], $b['capacity'], $b['room_name']]);

                // 3. Soft rule: the section's gaps that day if this slot is taken.
                $warnings = SchedulerRules::softSectionGaps([...$sectionDay, $probe]);
                $suggestions[] = [
                    'day_of_week' => $day, 'start_time' => "$start:00", 'end_time' => $end,
                    'recommended_room' => $free[0], 'fallback_rooms' => array_slice($free, 1),
                    'soft_warnings' => array_column($warnings, 'message'),
                ];
            }
        }

        return $suggestions;
    }
}
