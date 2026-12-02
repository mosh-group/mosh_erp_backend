<?php

namespace App\Services\R29;

use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

final class FieldAttendance
{
    public static function terminalOpening(array $profile, DateTimeInterface $now): ?array
    {
        if (Rules::mode($profile) !== 'field') return null;

        $matches = [];
        foreach ($profile['attendanceRecords'] ?? [] as $index => $record) {
            if (($record['source'] ?? '') !== 'zkteco' || ($record['status'] ?? '') !== 'recorded'
                || ($record['date'] ?? '') !== $now->format('Y-m-d') || empty($record['id'])
                || (int) ($record['zktecoEventCount'] ?? 0) !== 1 || !empty($record['outTime'])) {
                continue;
            }
            $text = $record['date'].' '.($record['inTime'] ?? '');
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $text, $now->getTimezone());
            if ($start && $start <= $now && $start->format('Y-m-d H:i') === $text) {
                $matches[] = ['id'=>$record['id'], 'startAt'=>$start->format(DATE_ATOM), 'recordIndex'=>$index];
            }
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function finish(array &$record, DateTimeInterface $time, string $source): bool
    {
        if (empty($record['startAt'])) return false;
        try {
            $start = new DateTimeImmutable($record['startAt']);
        } catch (Throwable) {
            return false;
        }
        $seconds = $time->getTimestamp() - $start->getTimestamp();
        if ($seconds < 0 || $seconds > 86400 || ($source === 'zkteco' && $seconds < 60)) return false;

        $record['endAt'] = $time->format(DATE_ATOM);
        $record['outTime'] = $time->format('H:i');
        $record['outDate'] = $time->format('Y-m-d');
        $record['hours'] = round($seconds / 3600, 4);
        $record['outSource'] = $source;
        return true;
    }
}
