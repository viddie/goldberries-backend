<?php

class Like extends DbObject
{
  public static string $table_name = 'like';
  public static array $valid_states = ['current', 'on_hold', 'soon', 'backlog'];

  public int $challenge_id;
  public int $player_id;
  public ?JsonDateTime $date_created = null;
  public bool $is_wishlist = false;
  public ?string $state = null;
  public ?int $progress = null;
  public ?string $comment = null;
  public ?JsonDateTime $date_updated = null;
  public ?int $time_taken = null;
  public ?int $low_death = null;

  // Linked Objects
  public ?Challenge $challenge = null;
  public ?Player $player = null;



  #region Abstract Functions
  function get_field_set()
  {
    return array(
      'challenge_id' => $this->challenge_id,
      'player_id' => $this->player_id,
      'date_created' => $this->date_created,
      'is_wishlist' => $this->is_wishlist,
      'state' => $this->state,
      'progress' => $this->progress,
      'comment' => $this->comment,
      'date_updated' => $this->date_updated,
      'time_taken' => $this->time_taken,
      'low_death' => $this->low_death,
    );
  }

  static function static_field_set()
  {
    return [
      'challenge_id',
      'player_id',
      'date_created',
      'is_wishlist',
      'state',
      'progress',
      'comment',
      'date_updated',
      'time_taken',
      'low_death',
    ];
  }

  function apply_db_data($arr, $prefix = '')
  {
    $this->id = intval($arr[$prefix . 'id']);
    $this->challenge_id = intval($arr[$prefix . 'challenge_id']);
    $this->player_id = intval($arr[$prefix . 'player_id']);
    $this->is_wishlist = $arr[$prefix . 'is_wishlist'] === 't';
    $this->date_created = new JsonDateTime($arr[$prefix . 'date_created']);

    if (isset($arr[$prefix . 'state']))
      $this->state = $arr[$prefix . 'state'];
    if (isset($arr[$prefix . 'progress']))
      $this->progress = intval($arr[$prefix . 'progress']);
    if (isset($arr[$prefix . 'comment']))
      $this->comment = $arr[$prefix . 'comment'];
    if (isset($arr[$prefix . 'date_updated']))
      $this->date_updated = new JsonDateTime($arr[$prefix . 'date_updated']);
    if (isset($arr[$prefix . 'time_taken']))
      $this->time_taken = intval($arr[$prefix . 'time_taken']);
    if (isset($arr[$prefix . 'low_death']))
      $this->low_death = intval($arr[$prefix . 'low_death']);
  }

  protected function do_expand_foreign_keys($DB, $depth, $expand_structure)
  {
    if ($expand_structure && isset($this->challenge_id)) {
      $this->challenge = Challenge::get_by_id($DB, $this->challenge_id, $depth - 1);
    }
    if (isset($this->player_id)) {
      $this->player = Player::get_by_id($DB, $this->player_id, $depth, false);
    }
  }
  #endregion

  #region Expand Batching
  protected function get_expand_list($level, $expand_structure)
  {
    $arr = [];
    if ($level > 1) {
      if ($expand_structure && $this->challenge_id !== null && $this->challenge !== null) {
        DbObject::merge_expand_lists($arr, $this->challenge->get_expand_list($level - 1, $expand_structure));
      }
      if ($this->player_id !== null && $this->player !== null) {
        DbObject::merge_expand_lists($arr, $this->player->get_expand_list($level - 1, false));
      }
      return $arr;
    }

    if ($expand_structure && $this->challenge_id !== null) {
      DbObject::add_to_expand_list($arr, Challenge::class, $this->challenge_id);
    }
    if ($this->player_id !== null) {
      DbObject::add_to_expand_list($arr, Player::class, $this->player_id);
    }
    return $arr;
  }

  protected function apply_expand_data($data, $level, $expand_structure)
  {
    if ($level > 1) {
      if ($expand_structure && $this->challenge_id !== null && $this->challenge !== null) {
        $this->challenge->apply_expand_data($data, $level - 1, $expand_structure);
      }
      if ($this->player_id !== null && $this->player !== null) {
        $this->player->apply_expand_data($data, $level - 1, false);
      }
      return;
    }

    if ($expand_structure && $this->challenge_id !== null) {
      $this->challenge = new Challenge();
      $this->challenge->apply_db_data(DbObject::get_object_from_data_list($data, Challenge::class, $this->challenge_id));
    }
    if ($this->player_id !== null) {
      $this->player = new Player();
      $this->player->apply_db_data(DbObject::get_object_from_data_list($data, Player::class, $this->player_id));
    }
  }
  #endregion

  #region Find Functions

  /**
   * Get all likes for a specific challenge, excluding likes of suspended players
   * @param resource $DB Database connection
   * @param int $challenge_id The challenge ID to get likes for
   * @return array Array of Like objects
   */
  static function getLikes($DB, int $challenge_id): array
  {
    $query = "SELECT * FROM \"like\" WHERE challenge_id = $1 AND " . Account::sql_not_suspended("\"like\".player_id") . " ORDER BY date_created DESC";
    $result = pg_query_params_or_die($DB, $query, [$challenge_id], "Failed to get likes for challenge {$challenge_id}");

    $likes = [];
    while ($row = pg_fetch_assoc($result)) {
      $like = new Like();
      $like->apply_db_data($row);
      $like->expand_foreign_keys($DB, 2, false);
      $likes[] = $like;
    }

    return $likes;
  }

  /**
   * Find a like by challenge_id and player_id
   * @param resource $DB Database connection
   * @param int $challenge_id The challenge ID
   * @param int $player_id The player ID
   * @return Like|false The Like object or false if not found
   */
  static function find_by_challenge_and_player($DB, int $challenge_id, int $player_id)
  {
    $query = "SELECT * FROM \"like\" WHERE challenge_id = $1 AND player_id = $2";
    $result = pg_query_params_or_die($DB, $query, [$challenge_id, $player_id], "Failed to find like for challenge {$challenge_id} and player {$player_id}");

    if (pg_num_rows($result) === 0) {
      return false;
    }

    $like = new Like();
    $like->apply_db_data(pg_fetch_assoc($result));
    return $like;
  }

  /**
   * Recalculate and update the likes count for a challenge
   * @param resource $DB Database connection
   * @param int $challenge_id The challenge ID to recalculate likes for
   * @return bool True on success, false on failure
   */
  static function recalculate_challenge_likes($DB, int $challenge_id): bool
  {
    // Count all likes for this challenge, ignoring likes of suspended players
    $query = "SELECT COUNT(*) as count FROM \"like\" WHERE challenge_id = $1 AND " . Account::sql_not_suspended("\"like\".player_id");
    $result = pg_query_params_or_die($DB, $query, [$challenge_id], "Failed to count likes for challenge {$challenge_id}");

    $row = pg_fetch_assoc($result);
    $count = intval($row['count']);

    // Update the challenge's likes count
    $update_query = "UPDATE challenge SET likes = $1 WHERE id = $2";
    pg_query_params_or_die($DB, $update_query, [$count, $challenge_id], "Failed to update likes count for challenge {$challenge_id}");

    return true;
  }

  /**
   * Recalculate the likes count of all challenges a player has liked (e.g. after the player's suspension changed)
   * @param resource $DB Database connection
   * @param int $player_id The player ID whose liked challenges should be recalculated
   */
  static function recalculate_player_likes($DB, int $player_id): void
  {
    $query = "UPDATE challenge SET likes = (
        SELECT COUNT(*) FROM \"like\" WHERE \"like\".challenge_id = challenge.id AND " . Account::sql_not_suspended("\"like\".player_id") . "
      )
      WHERE challenge.id IN (SELECT challenge_id FROM \"like\" WHERE player_id = $1)";
    pg_query_params_or_die($DB, $query, [$player_id], "Failed to recalculate likes for challenges liked by player {$player_id}");
  }

  static function get_player_wishlist($DB, int $player_id): array
  {
    return self::get_player_likes($DB, $player_id, true);
  }

  /**
   * Get all likes for a specific player, sorted by date_updated (or date_created if date_updated is null).
   * Returns an associative array with 'likes' (list of Like objects) and 'challenges' (challenge_id => Challenge).
   * @param resource $DB Database connection
   * @param int $player_id The player ID to get likes for
   * @return array { likes: Like[], challenges: array<int, Challenge> }
   */
  static function get_player_likes($DB, int $player_id, bool $wishlist_only = false): array
  {
    // Step 1: Fetch all like objects for the player
    $where_clause = $wishlist_only ? "AND is_wishlist = true" : "";
    $query = "SELECT * FROM \"like\" WHERE player_id = $1 $where_clause ORDER BY COALESCE(date_updated, date_created) DESC";
    $result = pg_query_params_or_die($DB, $query, [$player_id], "Failed to get likes for player {$player_id}");

    $likes = [];
    $challenge_ids = [];
    while ($row = pg_fetch_assoc($result)) {
      $like = new Like();
      $like->apply_db_data($row);
      $likes[] = $like;
      $challenge_ids[] = $like->challenge_id;
    }

    // Step 2: Batch-fetch all challenges from view_challenges
    $challenges = [];
    if (count($challenge_ids) > 0) {
      $challenges = Challenge::fetch_challenges_assoc($DB, $challenge_ids);
    }

    // Step 3: insert them into the like objects
    foreach ($likes as $like) {
      if (isset($challenges[$like->challenge_id])) {
        $like->challenge = $challenges[$like->challenge_id];
      }
    }

    return $likes;
  }

  /**
   * Get the summed up time taken of a player's wishlist entries, in seconds. Entries for challenges where the player
   * already has a verified, non-obsolete submission with a time taken are left out.
   * @param resource $DB Database connection
   * @param int $player_id The player ID to get the wishlist time for
   * @return int
   */
  static function get_player_wishlist_time($DB, int $player_id): int
  {
    $query = "SELECT SUM(l.time_taken) AS wishlist_time
      FROM \"like\" l
      WHERE l.player_id = $1
        AND l.is_wishlist = true
        AND l.time_taken > 0
        AND NOT EXISTS (
          SELECT 1 FROM submission s
          WHERE s.player_id = l.player_id
            AND s.challenge_id = l.challenge_id
            AND s.is_verified = true
            AND s.is_obsolete = false
            AND s.time_taken IS NOT NULL
        )";
    $result = pg_query_params_or_die($DB, $query, [$player_id], "Failed to get wishlist time for player {$player_id}");
    $row = pg_fetch_assoc($result);
    return intval($row['wishlist_time']);
  }

  /**
   * Get the wishlist entries of the given players on the given challenges that contain at least one piece of
   * information (progress or comment). Low death PBs require a progress, so they are covered by the progress check.
   * @param resource $DB Database connection
   * @param array $challenge_ids_by_player player_id => list of challenge IDs
   * @return array player_id => list of Like objects (without linked objects)
   */
  static function find_wishlist_info_for_players($DB, array $challenge_ids_by_player): array
  {
    if (count($challenge_ids_by_player) === 0)
      return [];

    $player_ids = [];
    $challenge_ids = [];
    foreach ($challenge_ids_by_player as $player_id => $ids) {
      foreach ($ids as $challenge_id) {
        $player_ids[] = intval($player_id);
        $challenge_ids[] = intval($challenge_id);
      }
    }
    if (count($player_ids) === 0)
      return [];

    // Pairs are matched by unnesting both arrays in parallel
    $query = "SELECT l.* FROM \"like\" l
      JOIN UNNEST($1::int[], $2::int[]) AS pair(player_id, challenge_id)
        ON l.player_id = pair.player_id AND l.challenge_id = pair.challenge_id
      WHERE l.is_wishlist = true AND (l.progress IS NOT NULL OR (l.comment IS NOT NULL AND l.comment <> ''))";
    $params = ["{" . implode(",", $player_ids) . "}", "{" . implode(",", $challenge_ids) . "}"];
    $result = pg_query_params_or_die($DB, $query, $params, "Failed to get wishlist entries for players");

    $likes = [];
    while ($row = pg_fetch_assoc($result)) {
      $like = new Like();
      $like->apply_db_data($row);
      $likes[$like->player_id][] = $like;
    }
    return $likes;
  }
  #endregion

  #region Utility Functions
  function __toString()
  {
    return "(Like, id:{$this->id}, challenge_id:{$this->challenge_id}, player_id:{$this->player_id})";
  }

  static function like_challenge($DB, int $challenge_id, int $player_id): void
  {
    $existing_like = self::find_by_challenge_and_player($DB, $challenge_id, $player_id);
    if ($existing_like !== false) {
      // Like already exists, no need to insert
      return;
    }

    $like = new Like();
    $like->challenge_id = $challenge_id;
    $like->player_id = $player_id;
    $like->date_created = new JsonDateTime();
    $like->insert($DB);
    self::recalculate_challenge_likes($DB, $challenge_id);
  }

  /**
   * Moves all likes/wishlist entries from one challenge to another (challenge merging).
   * If a player has an entry on both challenges, the target challenge's entry wins and the other is dropped.
   */
  static function transfer_challenge_likes($DB, int $from_challenge_id, int $to_challenge_id): void
  {
    pg_query_params_or_die(
      $DB,
      "UPDATE \"like\" src SET challenge_id = $2
       WHERE src.challenge_id = $1
         AND NOT EXISTS (
           SELECT 1 FROM \"like\" dst WHERE dst.challenge_id = $2 AND dst.player_id = src.player_id
         )",
      [$from_challenge_id, $to_challenge_id],
      "Failed to transfer likes"
    );
    pg_query_params_or_die($DB, "DELETE FROM \"like\" WHERE challenge_id = $1", [$from_challenge_id], "Failed to delete old likes");

    self::recalculate_challenge_likes($DB, $to_challenge_id);
  }
  #endregion
}
