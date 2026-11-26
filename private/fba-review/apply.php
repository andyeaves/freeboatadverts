<?php
/**
 * Daily review, step 3: apply the checker's results.
 * SEO fields go live at once (logged, with Undo in the dashboard widget).
 * Issues are only queued for a human; nothing is removed or moved here.
 * Seller's heading / ad text tidied (tidy_title, tidy_text): live with Undo, only if every number and
 * contact detail survives (fga_apply_tidy).
 * --tidy-only: one-off tidy of older ads (tidy-backfill.sh); applies tidy only, logged as bulk.
 * Usage: php apply.php results.json [--dry-run] [--tidy-only]
 * FreeBoatAdverts copy of freegunads.co.uk/private/fga-review/apply.php, without the gun facts (Action, Left-handed, Model, postcode).
 */
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST'] = 'freeboatadverts.com';
require '/home/web/web/freeboatadverts.com/public_html/wp-load.php';

$dry  = in_array( '--dry-run', $argv, true );
$tidy_only = in_array( '--tidy-only', $argv, true );
$raw  = file_get_contents( $argv[1] );
$data = json_decode( $raw, true );
if ( ! is_array( $data ) && preg_match( '/\[\s*\{.*\}\s*\]/s', $raw, $m ) ) {
	$data = json_decode( $m[0], true ); // tolerate stray text around the JSON
}
if ( ! is_array( $data ) ) {
	fwrite( STDERR, "Results are not valid JSON; nothing applied.\n" );
	exit( 1 );
}

$types = array( 'prohibited', 'scam', 'wrong_category', 'duplicate', 'sold', 'check', 'heading' );
$n     = array( 'checked' => 0, 'titles' => 0, 'descs' => 0, 'issues' => 0, 'skipped' => 0 );

/** Digits of a string, in order (for "no number lost" checks). */
function fga_digits( $s ) {
	return preg_replace( '/\D/', '', (string) $s );
}

/** Tidy the seller's heading / text. Returns what was changed, for the log line. */
function fga_apply_tidy( $id, $r, $dry, $bulk, &$n ) {
	$done = array();
	$p    = get_post( $id );
	if ( function_exists( 'fga_is_wanted' ) && fga_is_wanted( $id ) ) {
		return $done;
	}
	$t = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) ( $r['tidy_title'] ?? '' ) ) ) );
	$old_t = html_entity_decode( $p->post_title, ENT_QUOTES );
	if ( $t && $t !== $old_t ) {
		$a = str_split( fga_digits( $old_t ) );
		$b = str_split( fga_digits( $t ) );
		sort( $a );
		sort( $b );
		if ( mb_strlen( $t ) < 4 || mb_strlen( $t ) > 80 || $a !== $b || preg_match( '/[@]|https?:/i', $t ) ) {
			$done[] = 'title skipped (failed checks)';
		} else {
			if ( ! $dry ) {
				wp_update_post( array( 'ID' => $id, 'post_title' => $t ) );
				fga_rv_log_change( $id, 'title', $p->post_title, $t, 'Capitals, spelling and spacing tidied', $bulk );
			}
			$done[] = "title=$t";
			$n['tidy_title'] = ( $n['tidy_title'] ?? 0 ) + 1;
		}
	}
	$x = trim( str_replace( "\r", '', wp_strip_all_tags( (string) ( $r['tidy_text'] ?? '' ) ) ) );
	$old_x = trim( wp_strip_all_tags( html_entity_decode( $p->post_content, ENT_QUOTES ) ) );
	if ( $x && $x !== $old_x && ! preg_match( '/<(p|br|strong|b|ul|ol|li|a|h\d)[ >\/]/i', $p->post_content ) ) {
		$ok   = true;
		$newd = fga_digits( $x );
		foreach ( (array) preg_split( '/\D+/', preg_replace( '/(\d)[\s.,\-\/]+(?=\d)/', '$1', $old_x ), -1, PREG_SPLIT_NO_EMPTY ) as $g ) {
			if ( false === strpos( $newd, $g ) ) {
				$ok = false; // a number (price, phone, measurement) went missing
			}
		}
		$ratio = mb_strlen( $x ) / max( 1, mb_strlen( $old_x ) );
		if ( $ratio < 0.6 || $ratio > 1.6 || strlen( $newd ) > strlen( fga_digits( $old_x ) ) + 3 ) {
			$ok = false;
		}
		foreach ( array( '@', 'http', 'www.' ) as $needle ) {
			if ( false !== stripos( $x, $needle ) && false === stripos( $old_x, $needle ) ) {
				$ok = false;
			}
		}
		if ( ! $ok ) {
			$done[] = 'text skipped (failed checks)';
		} else {
			if ( ! $dry ) {
				wp_update_post( array( 'ID' => $id, 'post_content' => $x ) );
				fga_rv_log_change( $id, 'content', $p->post_content, $x, 'Sentence case, spelling and punctuation tidied', $bulk );
			}
			$done[] = 'text tidied';
			$n['tidy_text'] = ( $n['tidy_text'] ?? 0 ) + 1;
		}
	}
	if ( ! $dry ) {
		update_post_meta( $id, '_fga_tidy', time() );
	}
	return $done;
}

foreach ( $data as $r ) {
	$id = (int) ( $r['id'] ?? 0 );
	if ( ! $id || 'hp_listing' !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) ) {
		$n['skipped']++;
		continue;
	}

	if ( $tidy_only ) {
		$done = fga_apply_tidy( $id, $r, $dry, true, $n );
		if ( ! $dry ) {
			$rv = get_post_meta( $id, '_fga_review', true );
			if ( is_array( $rv ) ) {
				$rv['checked'] = time() + 120; // our edit, not the seller's: no re-check
				update_post_meta( $id, '_fga_review', $rv );
			}
		}
		echo "#$id " . get_the_title( $id ) . ( $done ? ' | ' . implode( ' | ', $done ) : '' ) . "\n";
		$n['checked']++;
		continue;
	}

	$name = isset( $r['seo_name'] ) ? trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $r['seo_name'] ) ) ) : '';
	$name = preg_replace( '/\s*-\s*(for sale.*|sold)$/i', '', $name );
	if ( $name && ( mb_strlen( $name ) > 50 || mb_strlen( $name ) < 6 || preg_match( '/[£$@]|\d{5,}/', $name ) ) ) {
		echo "skip title #$id (failed checks): $name\n";
		$name = '';
	}
	$desc = isset( $r['seo_desc'] ) ? trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $r['seo_desc'] ) ) ) : '';
	if ( $desc && ( mb_strlen( $desc ) > 170 || mb_strlen( $desc ) < 50 || preg_match( '/[@]|\d{6,}/', $desc ) ) ) {
		echo "skip desc #$id (failed checks)\n";
		$desc = '';
	}

	$issues = array();
	foreach ( (array) ( $r['issues'] ?? array() ) as $i ) {
		if ( ! in_array( $i['type'] ?? '', $types, true ) || empty( $i['why'] ) ) {
			continue;
		}
		if ( 'heading' === $i['type'] ) {
			$h = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) ( $i['heading'] ?? '' ) ) ) );
			if ( mb_strlen( $h ) < 8 || mb_strlen( $h ) > 70 || preg_match( '/[£$@]|\d{5,}/', $h ) ) {
				continue;
			}
			$i['heading'] = $h;
		}
		if ( 'wrong_category' === $i['type'] && ( empty( $i['cat'] ) || ! term_exists( (int) $i['cat'], 'hp_listing_category' ) ) ) {
			continue;
		}
		if ( 'wrong_category' === $i['type'] && in_array( (int) $i['cat'], wp_get_post_terms( $id, 'hp_listing_category', array( 'fields' => 'ids' ) ), true ) ) {
			continue;
		}
		$issues[] = $i;
	}

	echo "#$id " . get_the_title( $id ) . ( $name ? " | title: $name" : '' ) . ( $desc ? ' | desc' : '' ) . ( $issues ? ' | issues: ' . implode( ',', array_column( $issues, 'type' ) ) : '' ) . "\n";
	if ( $dry ) {
		continue;
	}
	if ( $name && fga_rv_set_seo( $id, 'seo_name', $name, $r['seo_name_why'] ?? '' ) ) {
		$n['titles']++;
	}
	if ( $desc && fga_rv_set_seo( $id, 'seo_desc', $desc, '' ) ) {
		$n['descs']++;
	}
	$tidied = fga_apply_tidy( $id, $r, $dry, false, $n );
	if ( $tidied ) {
		echo '   tidy: ' . implode( ' | ', $tidied ) . "\n";
	}
	fga_rv_set_issues( $id, $issues ); // after the tidy, so our edit doesn't look like a seller edit
	$n['issues'] += count( $issues );
	$n['checked']++;
}

echo ( $dry ? 'DRY RUN ' : '' ) . json_encode( $n ) . "\n";
