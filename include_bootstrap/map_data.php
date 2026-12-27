<?php

/**
 * Helper class for reading the converted map .bin files at cache/campaign_data/{campaign_id}/{file_key}.json.
 */
class MapData
{
  // Rooms without any of these entities are filler rooms. Keep in sync with spawnEntities in the frontend's MapDataDialog.jsx
  private const SPAWN_ENTITIES = ['player', 'VivHelper/InterRoomSpawner', 'ChroniaHelper/CustomSpawnPoint'];
  // Rooms with this entity are hidden in the anti-spoiler mode of the map viewer
  private const HIDE_ROOM_ENTITY = 'VivHelper/HideRoomInMap';

  // Extracts the name, position, size (in pixels), color and solid tiles of all rooms, without their other contents. The
  // color is the index of the room color in the map editor. The solid tiles are one line of text per row, where "0" is air
  public static function get_rooms(array $map_data): array
  {
    $rooms = [];
    foreach (self::get_child_elements($map_data, 'levels') as $level) {
      $attributes = $level['attributes'] ?? [];
      $entity_names = array_column(self::get_child_elements($level, 'entities'), 'name');
      $solids = self::get_child($level, 'solids');
      $rooms[] = [
        'name' => strval($attributes['name'] ?? '?'),
        'x' => $attributes['x'] ?? 0,
        'y' => $attributes['y'] ?? 0,
        'width' => $attributes['width'] ?? 0,
        'height' => $attributes['height'] ?? 0,
        'color' => $attributes['c'] ?? 0,
        'is_filler' => count(array_intersect(self::SPAWN_ENTITIES, $entity_names)) === 0,
        'is_hidden' => in_array(self::HIDE_ROOM_ENTITY, $entity_names, true),
        'solids' => strval($solids['attributes']['innerText'] ?? ''),
      ];
    }
    return $rooms;
  }

  // Returns the children of the first child element with the given name
  private static function get_child_elements(array $element, string $name): array
  {
    return self::get_child($element, $name)['children'] ?? [];
  }

  // Returns the first child element with the given name
  private static function get_child(array $element, string $name): ?array
  {
    foreach ($element['children'] ?? [] as $child) {
      if (($child['name'] ?? null) === $name) {
        return $child;
      }
    }
    return null;
  }
}
