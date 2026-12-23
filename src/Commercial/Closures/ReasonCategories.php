<?php

declare(strict_types=1);

namespace SCM\Commercial\Closures;

use SCM\Commercial\CommercialTaskReasons;
use SCM\Commercial\CompetitorAgencies;
use SCM\Core\Settings;

/**
 * Categoría de cada motivo de cierre, desistimiento y postergación, para elegirlos agrupados y sumarlos en Reportes › Motivos
 * de cierre. Los motivos conocidos traen la suya (ClosureCatalog); los que agrega la empresa quedan en «Otros» hasta que se
 * les elija una en Configuración › Motivos y listas. El reporte la calcula al leer: cambiarla reclasifica también lo anterior.
 */
final class ReasonCategories
{
  public const SETTING = 'commercial_task_reason_categories';
  /** Listas de CommercialTaskReasons con categorías. */
  public const LISTS = ['cierre', 'desistimiento', 'postergacion'];
  /** Las postergaciones van en las mismas categorías del documento que los cierres. */
  private const PAUSE_BY_CODE = [
    'P01' => 'personal', 'P02' => 'personal', 'P03' => 'personal', 'P04' => 'inventario', 'P05' => 'inventario', 'P06' => 'requisitos', 'P07' => 'requisitos', 'P08' => 'requisitos',
    'P09' => 'inmueble', 'P10' => 'precio', 'P11' => 'inmueble', 'P12' => 'personal', 'P13' => 'personal', 'P14' => 'contacto', 'P16' => 'requisitos', 'P17' => 'personal',
  ];
  /** Textos que comparten código con otro pero van en otra categoría: la aprobación interna depende de nosotros. */
  private const PAUSE_BY_TEXT = ['Esperando aprobación interna' => 'atencion'];
  /** Categorías que se usaron antes de tomar las del documento => la que les corresponde ahora (lo ya guardado en Configuración). */
  private const FORMER = ['competencia' => 'otros', 'negocio' => 'otros', 'interno' => 'otros', 'cliente' => 'personal'];
  /** Lo que antes de las categorías del documento estaba en «Pendiente nuestro» de postergación. */
  private const FORMER_PAUSE = ['interno' => 'atencion'];

  /** @return array<string,string> Categorías de una lista: clave => nombre. */
  public static function labels(string $list): array
  {
    return ClosureCatalog::CATEGORIES;
  }

  /** @return array<string,array<string,string>> Las elegidas en Configuración: lista => motivo (clave) => categoría. */
  public static function chosen(Settings $settings): array
  {
    try {
      $raw = $settings->get(self::SETTING, []);
    } catch (\Throwable) {
      $raw = [];
    }
    $out = [];
    foreach (self::LISTS as $list) {
      foreach (is_array($raw[$list] ?? null) ? $raw[$list] : [] as $key => $category) {
        if (is_string($category)) $category = ($list === 'postergacion' ? self::FORMER_PAUSE[$category] ?? null : null) ?? self::FORMER[$category] ?? $category;
        if (is_string($category) && isset(self::labels($list)[$category])) $out[$list][(string) $key] = $category;
      }
    }
    return $out;
  }

  /** @param array<string,array<string,string>> $chosen */
  public static function of(string $list, string $reason, array $chosen = []): string
  {
    return $chosen[$list][self::key($reason)] ?? self::automatic($list, $reason);
  }

  private static function automatic(string $list, string $reason): string
  {
    if ($list === 'postergacion') {
      foreach (self::PAUSE_BY_TEXT as $text => $category) {
        if (self::key($text) === self::key($reason)) return $category;
      }
      return self::PAUSE_BY_CODE[ClosureCatalog::pauseCode($reason)] ?? 'otros';
    }
    // Los que dicen qué pasó en vez de por qué (Encontró otro inmueble, Negocio realizado, Tarea duplicada…) quedan en Excepción.
    return ClosureCatalog::REASONS[ClosureCatalog::reasonCode($reason)][0] ?? 'otros';
  }

  /**
   * Los motivos agrupados por el nombre de su categoría, con «Otro» de último.
   * @param list<string> $reasons
   * @param array<string,array<string,string>> $chosen
   * @return array<string,list<string>>
   */
  public static function group(string $list, array $reasons, array $chosen = []): array
  {
    $groups = array_fill_keys(array_keys(self::labels($list)), []);
    $other = [];
    foreach ($reasons as $reason) {
      if (CommercialTaskReasons::isOther($reason)) {
        $other[] = $reason;
        continue;
      }
      $groups[self::of($list, $reason, $chosen)][] = $reason;
    }
    $groups['otros'] = array_merge($groups['otros'], $other);
    $out = [];
    foreach ($groups as $category => $items) {
      if ($items !== []) $out[self::labels($list)[$category]] = $items;
    }
    return $out;
  }

  /**
   * Lo que pinta Configuración: las categorías de cada lista y la de cada motivo.
   * @param array<string,list<string>> $lists CommercialTaskReasons::read
   * @return array{opciones:array<string,array<string,string>>,elegidas:array<string,array<string,string>>}
   */
  public static function view(Settings $settings, array $lists): array
  {
    $chosen = self::chosen($settings);
    $options = $current = [];
    foreach (self::LISTS as $list) {
      $options[$list] = self::labels($list);
      $current[$list] = [];
      foreach ($lists[$list] ?? [] as $reason) $current[$list][$reason] = self::of($list, $reason, $chosen);
    }
    return ['opciones' => $options, 'elegidas' => $current];
  }

  /**
   * Guarda solo las que cambian la categoría que el motivo ya trae.
   * @param array<string,mixed> $input lista => motivo => categoría
   */
  public static function save(Settings $settings, array $input, int $userId): void
  {
    $out = [];
    foreach (self::LISTS as $list) {
      foreach (is_array($input[$list] ?? null) ? $input[$list] : [] as $reason => $category) {
        $reason = trim((string) $reason);
        if ($reason === '' || CommercialTaskReasons::isOther($reason) || !is_string($category) || !isset(self::labels($list)[$category])) continue;
        if ($category !== self::automatic($list, $reason)) $out[$list][self::key($reason)] = $category;
      }
    }
    $settings->set(self::SETTING, $out, $userId);
    $settings->refresh();
  }

  private static function key(string $text): string
  {
    return (string) preg_replace('/[^a-z0-9]/', '', CompetitorAgencies::plain($text));
  }
}
