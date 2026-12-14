<?php
add_action( 'mb_relationships_init', function () {
	MB_Relationships_API::register( [
		'id'   => 'e2e_rel',
		'from' => 'mb_e2e',
		'to'   => 'page',
	] );
} );
