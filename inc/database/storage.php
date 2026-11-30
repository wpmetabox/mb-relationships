<?php
class MBR_Storage {
	/**
	 * Relationship factory.
	 *
	 * @var MBR_Relationship_Factory
	 */
	private $factory;

	public function __construct( MBR_Relationship_Factory $factory ) {
		$this->factory = $factory;
	}

	/**
	 * Retrieve metadata for the specified object.
	 *
	 * @param int        $object_id ID of the object metadata is for. In this case, it will be a row's id
	 *                              of table.
	 * @param string     $meta_key  Optional. Metadata key. If not specified, retrieve all metadata for
	 *                              the specified object. In this case, it will be column name.
	 * @param bool|array $args      Optional, default is false.
	 *                              If true, return only the first value of the specified meta_key.
	 *                              If is array, use the `single` element.
	 *                              This parameter has no effect if meta_key is not specified.
	 *
	 * @return mixed Single metadata value, or array of values.
	 */
	public function get( $object_id, $meta_key, $args = false ) {
		$object_id = (int) $object_id;
		$cache_key = "$object_id:$meta_key:" . wp_cache_get_last_changed( 'mb_relationships' );
		$cached    = wp_cache_get( $cache_key, 'mb_relationships' );
		if ( false !== $cached ) {
			return $cached;
		}

		$result = $this->query( $object_id, $meta_key );
		wp_cache_set( $cache_key, $result, 'mb_relationships' );
		return $result;
	}

	private function query( $object_id, $meta_key ) {
		global $wpdb;

		$type         = $this->get_type( $meta_key );
		$relationship = $this->factory->get( $type );

		if ( $relationship->reciprocal ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$results = $wpdb->get_results( $wpdb->prepare(
				"SELECT `to`, `ID`, `order_from` AS `order`
				FROM {$wpdb->mb_relationships}
				WHERE `from`=%d AND `type`=%s 
				UNION
				SELECT `from`, `ID`, `order_to` AS `order`
				FROM {$wpdb->mb_relationships}
				WHERE `to`=%d AND `type`=%s
				ORDER BY `order` ASC, `ID` DESC",
				$object_id,
				$type,
				$object_id,
				$type
			), ARRAY_N );

			return array_map( function ( $pair ) {
				return reset( $pair );
			}, $results );
		}

		$target = $this->get_target( $meta_key );
		$source = $this->get_source( $meta_key );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_col( $wpdb->prepare(
			"SELECT `$target` FROM {$wpdb->mb_relationships} WHERE `$source`=%d AND `type`=%s ORDER BY order_$source", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$object_id,
			$type
		) );
	}

	/**
	 * Add metadata to cache
	 *
	 * @param int    $object_id  ID of the object metadata is for.
	 * @param string $meta_key   Metadata key.
	 * @param mixed  $meta_value Metadata value. Must be serializable if non-scalar.
	 * @param bool   $unique     Optional, default is false.
	 *                           Whether the specified metadata key should be unique for the object.
	 *                           If true, and the object already has a value for the specified metadata key,
	 *                           no change will be made.
	 */
	public function add( $object_id, $meta_key, $meta_value, $unique = false ) {
	}

	/**
	 * Update object relationships.
	 *
	 * @param int    $object_id  ID of the object metadata is for.
	 * @param string $meta_key   Metadata key.
	 * @param mixed  $meta_value Metadata value. Must be serializable if non-scalar.
	 * @param mixed  $prev_value Optional. If specified, only update existing metadata entries with
	 *                           the specified value. Otherwise, update all entries.
	 *
	 * @return bool
	 */
	public function update( $object_id, $meta_key, $meta_value, $prev_value = '' ) {
		$type         = $this->get_type( $meta_key );
		$relationship = $this->factory->get( $type );

		if ( empty( $relationship ) ) {
			return false;
		}

		global $wpdb;

		$meta_value = array_unique( array_filter( (array) $meta_value ) );
		$target     = $this->get_target( $meta_key );
		$source     = $this->get_source( $meta_key );
		$orders     = $this->get_target_orders( $object_id, $type, $source, $target );

		$this->delete( $object_id, $meta_key );

		$x = 0;

		foreach ( $meta_value as $id ) {
			if ( ! empty( $relationship->{$target}['has_one_relationship'] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$count = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->mb_relationships} WHERE `{$target}` = %d AND `type` = %s AND `{$source}` != %d",
						$id,
						$type,
						$object_id
					)
				);

				if ( $count > 0 ) {
					continue;
				}
			}

			if ( ! empty( $relationship->{$source}['has_one_relationship'] ) && $x > 0 ) {
				continue;
			}

			++$x;
			$order = isset( $orders[ $id ] ) ? $orders[ $id ] : 0;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert( $wpdb->mb_relationships, [
				$source         => $object_id,
				$target         => $id,
				'type'          => $type,
				"order_$source" => $x,
				"order_$target" => $order,
			], [ '%d', '%d', '%s', '%d', '%d' ] );
		}
		wp_cache_set_last_changed( 'mb_relationships' );
		return true;
	}

	/**
	 * Delete object relationships.
	 *
	 * @param int    $object_id  ID of the object metadata is for.
	 * @param string $meta_key   Metadata key. If empty, delete row.
	 * @param mixed  $meta_value Optional. Metadata value. Must be serializable if non-scalar. If specified, only delete
	 *                           metadata entries with this value. Otherwise, delete all entries with the specified meta_key.
	 *                           Pass `null, `false`, or an empty string to skip this check. (For backward compatibility,
	 *                           it is not possible to pass an empty string to delete those entries with an empty string
	 *                           for a value).
	 * @param bool   $delete_all Optional, default is false. If true, delete matching metadata entries for all objects,
	 *                           ignoring the specified object_id. Otherwise, only delete matching metadata entries for
	 *                           the specified object_id.
	 *
	 * @return bool True on successful delete, false on failure.
	 */
	public function delete( $object_id, $meta_key = '', $meta_value = '', $delete_all = false ) {
		global $wpdb;

		$type   = $this->get_type( $meta_key );
		$source = $this->get_source( $meta_key );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->mb_relationships, [
			$source => $object_id,
			'type'  => $type,
		] );

		$relationship = $this->factory->get( $type );
		if ( $relationship->reciprocal ) {
			$target = $this->get_target( $meta_key );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $wpdb->mb_relationships, [
				$target => $object_id,
				'type'  => $type,
			] );
		}
		wp_cache_set_last_changed( 'mb_relationships' );
		return true;
	}

	/**
	 * Get relationship type from submitted field name "{$type}_to" or "{$type}_from".
	 *
	 * @param string $name Submitted field name.
	 * @return string
	 */
	private function get_type( $name ) {
		return substr( $name, 0, -1 - strlen( $this->get_target( $name ) ) );
	}

	/**
	 * Get relationship target from submitted field name "{$type}_to" or "{$type}_from".
	 *
	 * @param string $name Submitted field name.
	 * @return string
	 */
	private function get_target( $name ) {
		return '_to' === substr( $name, -3 ) ? 'to' : 'from';
	}

	/**
	 * Get relationship source from submitted field name "{$type}_to" or "{$type}_from".
	 *
	 * @param string $name Submitted field name.
	 * @return string
	 */
	private function get_source( $name ) {
		$target = $this->get_target( $name );
		return 'to' === $target ? 'from' : 'to';
	}

	/**
	 * Get orders of connected objects (in the target column).
	 *
	 * @return array Array of [object_id => order].
	 */
	private function get_target_orders( $object_id, $type, $source, $target ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$items = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT `$target` AS `id`, `order_$target` AS `order` FROM {$wpdb->mb_relationships} WHERE `$source` = %d AND `type` = %s
			UNION SELECT `$source` AS `id`, `order_$source` AS `order` FROM {$wpdb->mb_relationships} WHERE `$target` = %d AND `type` = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$object_id,
			$type,
			$object_id,
			$type
		), ARRAY_A );
		return wp_list_pluck( $items, 'order', 'id' );
	}
}
