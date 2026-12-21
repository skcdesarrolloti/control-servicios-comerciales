<?php

declare(strict_types=1);

namespace SCM\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Reloj de horas hábiles en Colombia: suma y mide minutos solo dentro del horario laboral (por defecto lunes a viernes de
 * 8 a 12 y de 14 a 18, sábado de 8 a 12), sin domingos ni festivos nacionales (ColombiaBusinessCalendar).
 */
final class BusinessHoursClock
{
  /** Franjas por tipo de día, en HH:MM. */
  public const DEFAULT_SCHEDULE = ['semana' => [['08:00', '12:00'], ['14:00', '18:00']], 'sabado' => [['08:00', '12:00']]];
  /** Tope de días que se recorren al sumar (un horario sin franjas no debe quedar dando vueltas). */
  private const MAX_DAYS = 1500;

  /** @var array{semana:list<array{0:string,1:string}>,sabado:list<array{0:string,1:string}>} */
  private array $schedule;
  private DateTimeZone $zone;

  /** @param array<string,mixed> $schedule */
  public function __construct(array $schedule = self::DEFAULT_SCHEDULE)
  {
    $this->schedule = self::validSchedule($schedule) ?? self::DEFAULT_SCHEDULE;
    $this->zone = new DateTimeZone(ColombiaBusinessCalendar::TIMEZONE);
  }

  /**
   * El horario limpio, o null si alguna franja no sirve (hora mal escrita, fin antes del inicio, franjas cruzadas) o si no
   * hay horario entre semana.
   * @param array<string,mixed> $schedule
   * @return array{semana:list<array{0:string,1:string}>,sabado:list<array{0:string,1:string}>}|null
   */
  public static function validSchedule(array $schedule): ?array
  {
    $out = ['semana' => [], 'sabado' => []];
    foreach (array_keys($out) as $day) {
      $previous = '';
      foreach (is_array($schedule[$day] ?? null) ? $schedule[$day] : [] as $window) {
        $from = is_array($window) ? (string) ($window[0] ?? '') : '';
        $to = is_array($window) ? (string) ($window[1] ?? '') : '';
        foreach ([$from, $to] as $hour) {
          if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $hour) !== 1) return null;
        }
        if ($to <= $from || $from < $previous) return null;
        $out[$day][] = [$from, $to];
        $previous = $to;
      }
    }
    return $out['semana'] === [] ? null : $out;
  }

  /** @return array{semana:list<array{0:string,1:string}>,sabado:list<array{0:string,1:string}>} */
  public function schedule(): array
  {
    return $this->schedule;
  }

  /** @return list<array{0:int,1:int}> Franjas laborales de ese día (vacío en domingo o festivo). */
  private function windows(DateTimeImmutable $day): array
  {
    if (!ColombiaBusinessCalendar::isBusinessDay($day)) {
      return [];
    }
    $out = [];
    foreach ($this->schedule[$day->format('N') === '6' ? 'sabado' : 'semana'] as [$from, $to]) {
      $out[] = [$day->modify($from)->getTimestamp(), $day->modify($to)->getTimestamp()];
    }
    return $out;
  }

  private function day(int $timestamp): DateTimeImmutable
  {
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone($this->zone)->setTime(0, 0);
  }

  /** Momento en que se cumplen esos minutos hábiles contados desde $from. */
  public function addMinutes(int $from, int $minutes): int
  {
    return $this->addSeconds($from, max(0, $minutes) * 60);
  }

  public function addSeconds(int $from, int $seconds): int
  {
    $day = $this->day($from);
    for ($i = 0; $i < self::MAX_DAYS; $i++, $day = $day->modify('+1 day')) {
      foreach ($this->windows($day) as [$start, $end]) {
        $start = max($start, $from);
        if ($start >= $end) continue;
        if ($end - $start >= $seconds) return $start + $seconds;
        $seconds -= $end - $start;
      }
    }
    throw new \RuntimeException('No se pudo calcular el plazo con el horario configurado.');
  }

  /** Segundos hábiles entre dos momentos. */
  public function elapsedSeconds(int $from, int $to): int
  {
    $total = 0;
    for ($day = $this->day($from); $day->getTimestamp() < $to; $day = $day->modify('+1 day')) {
      foreach ($this->windows($day) as [$start, $end]) {
        $total += max(0, min($end, $to) - max($start, $from));
      }
    }
    return $total;
  }

  public function elapsedMinutes(int $from, int $to): int
  {
    return intdiv($this->elapsedSeconds($from, $to), 60);
  }

  public function isOpen(int $timestamp): bool
  {
    foreach ($this->windows($this->day($timestamp)) as [$start, $end]) {
      if ($timestamp >= $start && $timestamp < $end) return true;
    }
    return false;
  }
}
