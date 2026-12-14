<?php

namespace App\Biometric\Drivers;

use App\Biometric\PunchLog;
use App\Biometric\WallClock;
use App\Models\BiometricDevice;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hikvision access-control terminals (DS-K1T… face + fingerprint). Two senders post to the same hook URL:
 * the terminal's own "HTTP Listening" push, or the HikvisionIsupServer webhook for terminals on ISUP 5.0.
 * Body is JSON, either raw or in a multipart part named event_log / AccessControllerEvent
 * (face snapshots come as extra file parts and are ignored, never stored).
 */
class HikvisionDriver
{
    private const MAJOR_EVENT_ACCESS = 5;

    // Always 200: otherwise the terminal re-sends the same event in a loop.
    public function acknowledge(): Response
    {
        return response('OK', 200);
    }

    /**
     * What to type into the terminal's HTTP Listening screen, as separate values the Admin can copy.
     *
     * @return array{host:string,port:int,path:string,url:string,https:bool}
     */
    public function connectionInfo(BiometricDevice $device, string $baseUrl): array
    {
        $https = str_starts_with($baseUrl, 'https');

        return ['host' => parse_url($baseUrl, PHP_URL_HOST) ?: $baseUrl,
            'port' => parse_url($baseUrl, PHP_URL_PORT) ?: ($https ? 443 : 80),
            'path' => $device->hookPath(), 'url' => rtrim($baseUrl, '/').$device->hookPath(), 'https' => $https];
    }

    /** @return PunchLog[] */
    public function parse(Request $request, BiometricDevice $device): array
    {
        $event = $this->normalize($this->extractEvent($request) ?? []);
        if ($event['major'] !== self::MAJOR_EVENT_ACCESS) {
            return [];
        }
        // majorEventType 5 covers granted AND denied access (failed face/fingerprint, no permission, …).
        if (! in_array($event['sub'], config('biometric.hikvision.pass_sub_events', []), true)) {
            return [];
        }
        $employee = $event['employee'];
        $time = $event['time'];
        if (! is_scalar($employee) || trim((string) $employee) === '' || strlen(trim((string) $employee)) > 64 || ! is_string($time) || $time === '') {
            return [];
        }
        $type = match ($event['status']) {
            'checkIn', 'breakIn', 'overtimeIn', 'In' => PunchLog::IN,
            'checkOut', 'breakOut', 'overtimeOut', 'Out' => PunchLog::OUT,
            default => null,
        };
        try {
            $wallClock = WallClock::parse($time, $device->timezone());
        } catch (\Throwable) {
            return [];
        }

        return [new PunchLog(trim((string) $employee), $wallClock, $type)];
    }

    /**
     * One shape for both senders:
     *  - the terminal itself (HTTP Listening): {dateTime, AccessControllerEvent:{majorEventType, subEventType, employeeNoString, attendanceStatus}}
     *  - the HikvisionIsupServer webhook (ISUP 5.0): {EmployeeId, EventTime, MajorEventType, SubEventType, AttendanceStatus, Direction}
     *
     * @return array{major:int,sub:int,employee:mixed,time:mixed,status:mixed}
     */
    private function normalize(array $event): array
    {
        if (array_key_exists('EmployeeId', $event) || array_key_exists('MajorEventType', $event)) {
            $status = $event['AttendanceStatus'] ?? null;

            return ['major' => (int) ($event['MajorEventType'] ?? 0), 'sub' => (int) ($event['SubEventType'] ?? 0),
                'employee' => $event['EmployeeId'] ?? null, 'time' => $event['EventTime'] ?? null,
                'status' => is_string($status) && $status !== '' ? $status : ($event['Direction'] ?? null)];
        }
        $ace = is_array($event['AccessControllerEvent'] ?? null) ? $event['AccessControllerEvent'] : [];
        $employee = $ace['employeeNoString'] ?? null;
        if (! is_scalar($employee) || trim((string) $employee) === '') {
            $employee = $ace['employeeNo'] ?? null;
        }

        return ['major' => (int) ($ace['majorEventType'] ?? 0), 'sub' => (int) ($ace['subEventType'] ?? 0),
            'employee' => $employee, 'time' => $event['dateTime'] ?? null, 'status' => $ace['attendanceStatus'] ?? null];
    }

    private function extractEvent(Request $request): ?array
    {
        foreach (['event_log', 'AccessControllerEvent'] as $part) {
            $value = $request->input($part);
            if (is_string($value) && is_array($decoded = json_decode($value, true))) {
                return $decoded;
            }
            // Some firmware sends the JSON part as an uploaded file instead of a form field.
            $file = $request->file($part);
            if ($file instanceof UploadedFile && $file->getSize() <= 65536 && is_array($decoded = json_decode($file->get(), true))) {
                return $decoded;
            }
        }
        $decoded = json_decode($request->getContent(), true);

        return is_array($decoded) ? $decoded : null;
    }
}
