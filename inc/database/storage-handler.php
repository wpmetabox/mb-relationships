<?php
/**
 * Storage handler, which sets the correct storage for meta box objects.
 *
 * @package    Meta Box
 * @subpackage MB Relationships
 */

/**
 * Storage handler class.
 */
class MBR_Storage_Handler {
	/**
	 * Reference to relationship factory.
	 *
	 * @var MBR_Relationship_Factory
	 */
	protected $factory;

	/**
	 * The storage object for relationships table.
	 *
	 * @var RWMB_Storage_Interface
	 */
	protected $storage;

	/**
	 * Constructor.
	 *
	 * @param MBR_Relationship_Factory $factory Reference to relationship factory.
	 */
	public function __construct( MBR_Relationship_Factory $factory ) {
		$this->factory = $factory;
	}

	/**
	 * Class initialize.
	 */
	public function init() {
		add_filter( 'rwmb_get_storage', [ $this, 'filter_storage' ], 10, 3 );
		add_action( 'deleted_post', [ $this, 'delete_object_data' ] );
		add_action( 'deleted_user', [ $this, 'delete_object_data' ] );
		add_action( 'delete_term', [ $this, 'delete_object_data' ] );
		add_action( 'mbct_after_delete', [ $this, 'delete_model_data' ], 10, 2 );
	}

	/**
	 * Filter storage object.
	 *
	 * @param RWMB_Storage_Interface $storage     Storage object.
	 * @param string                 $object_type Object type.
	 * @param RW_Meta_Box            $meta_box    Meta box object.
	 *
	 * @return mixed
	 */
	public function filter_storage( $storage, $object_type, $meta_box ) {
		global $wpdb;

		if ( ! $meta_box || ! $this->is_relationships( $meta_box ) ) {
			return $storage;
		}
		if ( ! $this->storage ) {
			$this->storage = new MBR_Storage( $this->factory );
		}

		return $this->storage;
	}

	/**
	 * Check if meta box is relationships.
	 *
	 * @param RW_Meta_Box $meta_box Meta box object.
	 *
	 * @return bool
	 */
	protected function is_relationships( $meta_box ) {
		return 'relationships_table' === $meta_box->storage_type;
	}

	/**
	 * Delete object data in cache and in the database.
	 *
	 * @param int $object_id Object ID.
	 */
	public function delete_object_data( $object_id ) {
		$object_type   = str_replace( [ 'deleted_', 'delete_' ], '', current_filter() );
		$relationships = $this->factory->filter_by( $object_type );
		foreach ( $relationships as $relationship ) {
			$setting = $this->factory->get_settings( $relationship->id );
			$target  = null;
			if ( $setting['from']['object_type'] !== $setting['to']['object_type'] ) {
				$target = $setting['from']['object_type'] === $object_type ? 'from' : 'to';
			}
			$this->delete_object_relationships( $object_id, $relationship->id, $target );
		}
	}

	/**
	 * Delete relationship rows when a custom table row is deleted.
	 * Only affects relationships whose model side uses this table.
	 *
	 * @param int         $object_id Row ID.
	 * @param string|null $table     Custom table name.
	 */
	public function delete_model_data( int $object_id, $table = '' ): void {
		if ( ! is_string( $table ) || ! $table || ! class_exists( \MetaBox\CustomTable\Model\Factory::class ) ) {
			return;
		}

		$relationships = $this->factory->filter_by( 'model' );
		foreach ( $relationships as $relationship ) {
			$setting = $this->factory->get_settings( $relationship->id );
			$sides   = [];

			foreach ( [ 'from', 'to' ] as $side ) {
				if ( ( $setting[ $side ]['object_type'] ?? '' ) !== 'model' ) {
					continue;
				}
				$model = \MetaBox\CustomTable\Model\Factory::get( $setting[ $side ]['field']['model'] ?? '' );
				if ( $model && $model->table === $table ) {
					$sides[] = $side;
				}
			}

			if ( ! $sides ) {
				continue;
			}

			$target = 1 === count( $sides ) ? $sides[0] : null;
			$this->delete_object_relationships( $object_id, $relationship->id, $target );
		}
	}

	/**
	 * Delete all relationships to an object.
	 *
	 * @param int    $object_id ID of the object metadata is for.
	 * @param string $type      The relationship type.
	 * @param string $target    The relationship target.
	 */
	protected function delete_object_relationships( $object_id, $type, $target ) {
		global $wpdb;

		if ( $target ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->mb_relationships WHERE `type`=%s AND `$target`=%d", $type, $object_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->mb_relationships WHERE `type`=%s AND (`from`=%d OR `to`=%d)", $type, $object_id, $object_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		wp_cache_set_last_changed( 'mb_relationships' );
	}
}
