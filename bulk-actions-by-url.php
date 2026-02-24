<?php
/**
 * Plugin Name: Bulk Post Changes by URL
 * Description: Bulk delete, noindex, unpublish (set to draft), or change category of WordPress posts by their URLs. Also supports delete/noindex for category and tag URLs.
 * Version:     1.5
 * Author:      Jase Rodley
 * Author URI:  https://jaserodley.com/consulting/
 * License:     GPL2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Register the admin submenu under Tools.
 */
function bdpbu_register_menu() {
    add_submenu_page(
        'tools.php',
        'Bulk Post Changes',
        'Bulk Post Changes',
        'manage_options',
        'bulk-post-changes',
        'bdpbu_admin_page'
    );
}
add_action( 'admin_menu', 'bdpbu_register_menu' );

/**
 * Admin page content.
 */
function bdpbu_admin_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to access this page.', 'bulk-actions-by-url' ) );
    }

    $submitted_urls = isset( $_POST['urls'] ) ? sanitize_textarea_field( wp_unslash( $_POST['urls'] ) ) : '';
    $selected_category = isset( $_POST['new_category'] ) ? intval( $_POST['new_category'] ) : 0;
    ?>
    <div class="wrap">
        <h1>Bulk Post and Taxonomy Actions by URL</h1>
        <p>Paste one URL per line. URLs must belong to this site.</p>
        <form method="post" enctype="multipart/form-data">
            <label for="urls"><strong>URLs (one per line)</strong></label>
            <textarea name="urls" id="urls" rows="12" cols="80" placeholder="https://example.com/post-slug/" required><?php echo esc_textarea( $submitted_urls ); ?></textarea>

            <?php wp_nonce_field( 'bdpbu_bulk_action', 'bdpbu_nonce' ); ?>

            <br><br>
            <input type="submit" name="bdpbu_submit_delete" value="Delete Posts/Categories/Tags" class="button button-primary" onclick="return confirm('This permanently deletes matched content. Continue?');">
            <input type="submit" name="bdpbu_submit_noindex" value="Apply Noindex to Posts/Categories/Tags" class="button">
            <input type="submit" name="bdpbu_submit_unpublish" value="Unpublish Posts (Set to Draft)" class="button" onclick="return confirm('This will set matched posts to draft. Continue?');">

            <br><br>
            <label for="new_category"><strong>New Category (for posts only)</strong></label>
            <select name="new_category" id="new_category">
                <option value="0">Select a category</option>
                <?php
                $categories = get_categories( array( 'hide_empty' => false ) );
                foreach ( $categories as $category ) {
                    $selected = selected( $selected_category, intval( $category->term_id ), false );
                    echo '<option value="' . esc_attr( $category->term_id ) . '" ' . $selected . '>' . esc_html( $category->name ) . '</option>';
                }
                ?>
            </select>
            <input type="submit" name="bdpbu_submit_category" value="Replace Post Categories" class="button" onclick="return confirm('This will replace existing categories on matched posts. Continue?');">
        </form>
    </div>
    <?php

    if ( isset( $_POST['bdpbu_submit_delete'] ) ) {
        bdpbu_bulk_delete_items();
    }

    if ( isset( $_POST['bdpbu_submit_noindex'] ) ) {
        bdpbu_bulk_noindex_items();
    }

    if ( isset( $_POST['bdpbu_submit_unpublish'] ) ) {
        bdpbu_bulk_unpublish_posts();
    }

    if ( isset( $_POST['bdpbu_submit_category'] ) ) {
        bdpbu_bulk_change_category();
    }
}

/**
 * Helpers
 */
function bdpbu_verify_nonce() {
    return isset( $_POST['bdpbu_nonce'] ) && wp_verify_nonce( $_POST['bdpbu_nonce'], 'bdpbu_bulk_action' );
}

function bdpbu_get_url_list_from_post() {
    $urls = isset( $_POST['urls'] ) ? wp_unslash( $_POST['urls'] ) : '';
    if ( ! is_string( $urls ) || trim( $urls ) === '' ) {
        return array();
    }

    $urls = sanitize_textarea_field( $urls );
    $lines = preg_split( '/\r\n|\r|\n/', $urls );
    $clean = array();

    foreach ( $lines as $line ) {
        $line = trim( $line );
        if ( $line === '' ) {
            continue;
        }

        if ( strpos( $line, '/' ) === 0 ) {
            $line = home_url( $line );
        }

        $url = esc_url_raw( $line );
        if ( $url === '' ) {
            continue;
        }

        $clean[] = $url;
    }

    return array_values( array_unique( $clean ) );
}

function bdpbu_get_term_bases() {
    $cat_base = get_option( 'category_base' );
    $tag_base = get_option( 'tag_base' );
    if ( empty( $cat_base ) ) { $cat_base = 'category'; }
    if ( empty( $tag_base ) ) { $tag_base = 'tag'; }
    return array( trim( $cat_base, '/' ), trim( $tag_base, '/' ) );
}

function bdpbu_normalize_host( $host ) {
    $host = strtolower( trim( (string) $host ) );
    return preg_replace( '/^www\./', '', $host );
}

function bdpbu_is_local_url( $url ) {
    $url_host = parse_url( $url, PHP_URL_HOST );
    if ( empty( $url_host ) ) {
        return false;
    }

    $site_host = parse_url( home_url(), PHP_URL_HOST );
    if ( empty( $site_host ) ) {
        return false;
    }

    return bdpbu_normalize_host( $url_host ) === bdpbu_normalize_host( $site_host );
}

/**
 * Resolve a URL to either a post (post/page/cpt) or a term (category/tag).
 * Returns:
 *   ['type' => 'post', 'id' => (int)] OR
 *   ['type' => 'term', 'term_id' => (int), 'taxonomy' => 'category'|'post_tag']
 *   or null if not resolvable.
 */
function bdpbu_resolve_url_target( $url ) {
    if ( ! bdpbu_is_local_url( $url ) ) {
        return null;
    }

    // First try posts/pages via core.
    $post_id = url_to_postid( $url );
    if ( $post_id ) {
        return array( 'type' => 'post', 'id' => $post_id );
    }

    // Try to detect category/tag archives.
    $path = parse_url( $url, PHP_URL_PATH );
    if ( ! $path ) { return null; }

    $path = trim( $path, '/' );
    if ( $path === '' ) { return null; }

    // Remove common archive pagination segments like page/2
    $parts = array_values( array_filter( explode( '/', $path ) ) );
    $count = count( $parts );
    if ( $count >= 2 && $parts[ $count - 2 ] === 'page' && is_numeric( $parts[ $count - 1 ] ) ) {
        // Drop trailing pagination
        array_pop( $parts );
        array_pop( $parts );
    }

    list( $cat_base, $tag_base ) = bdpbu_get_term_bases();

    // Find base position
    $cat_pos = array_search( $cat_base, $parts, true );
    $tag_pos = array_search( $tag_base, $parts, true );

    $taxonomy = '';
    if ( $cat_pos !== false ) {
        $taxonomy = 'category';
    } elseif ( $tag_pos !== false ) {
        $taxonomy = 'post_tag';
    } else {
        // Not a category or tag archive path
        return null;
    }

    // The last segment should be the term slug
    $slug = end( $parts );
    if ( empty( $slug ) ) { return null; }

    $term = get_term_by( 'slug', $slug, $taxonomy );
    if ( $term && ! is_wp_error( $term ) ) {
        return array( 'type' => 'term', 'term_id' => (int) $term->term_id, 'taxonomy' => $taxonomy );
    }

    return null;
}

/**
 * Delete posts/pages or categories/tags based on URL list.
 */
function bdpbu_bulk_delete_items() {
    if ( ! bdpbu_verify_nonce() ) {
        echo '<div class="notice notice-error"><p>Nonce verification failed. Please try again.</p></div>';
        return;
    }

    $url_list = bdpbu_get_url_list_from_post();
    if ( empty( $url_list ) ) {
        echo '<div class="notice notice-error"><p>No valid URLs provided.</p></div>';
        return;
    }

    $deleted_posts = 0;
    $deleted_terms = 0;
    $permission_denied = 0;
    $not_found = array();

    foreach ( $url_list as $url ) {
        $target = bdpbu_resolve_url_target( $url );

        if ( ! $target ) {
            $not_found[] = esc_html( $url );
            continue;
        }

        if ( $target['type'] === 'post' ) {
            if ( current_user_can( 'delete_post', $target['id'] ) ) {
                if ( wp_delete_post( $target['id'], true ) ) {
                    $deleted_posts++;
                } else {
                    $not_found[] = esc_html( $url );
                }
            } else {
                $permission_denied++;
            }
        } elseif ( $target['type'] === 'term' ) {
            if ( current_user_can( 'manage_categories' ) ) {
                $res = wp_delete_term( $target['term_id'], $target['taxonomy'] );
                if ( is_wp_error( $res ) ) {
                    $not_found[] = esc_html( $url );
                } else {
                    $deleted_terms++;
                }
            } else {
                $permission_denied++;
            }
        }
    }

    echo '<div class="notice notice-success"><p>Deleted ' . intval( $deleted_posts ) . ' post(s) and ' . intval( $deleted_terms ) . ' term(s).</p></div>';
    if ( ! empty( $not_found ) ) {
        echo '<div class="notice notice-warning"><p>Could not match or delete ' . count( $not_found ) . ' URL(s). First few: ' . implode( ', ', array_slice( $not_found, 0, 5 ) ) . '</p></div>';
    }
    if ( $permission_denied > 0 ) {
        echo '<div class="notice notice-error"><p>Skipped ' . intval( $permission_denied ) . ' URL(s) due to insufficient permissions.</p></div>';
    }
}

/**
 * Apply noindex to posts/pages or categories/tags based on URL list.
 * Supports Yoast, Rank Math, All in One SEO, The SEO Framework.
 */
function bdpbu_bulk_noindex_items() {
    if ( ! bdpbu_verify_nonce() ) {
        echo '<div class="notice notice-error"><p>Nonce verification failed. Please try again.</p></div>';
        return;
    }

    $url_list = bdpbu_get_url_list_from_post();
    if ( empty( $url_list ) ) {
        echo '<div class="notice notice-error"><p>No valid URLs provided.</p></div>';
        return;
    }

    $updated_posts = 0;
    $updated_terms = 0;
    $permission_denied = 0;
    $not_found = array();

    foreach ( $url_list as $url ) {
        $target = bdpbu_resolve_url_target( $url );

        if ( ! $target ) {
            $not_found[] = esc_html( $url );
            continue;
        }

        if ( $target['type'] === 'post' ) {
            $post_id = $target['id'];
            if ( ! current_user_can( 'edit_post', $post_id ) ) {
                $permission_denied++;
                continue;
            }

            // Yoast
            update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '1' );
            // Rank Math
            update_post_meta( $post_id, 'rank_math_robots', 'noindex' );
            // All in One SEO
            update_post_meta( $post_id, 'aioseop_noindex', '1' );
            // The SEO Framework
            update_post_meta( $post_id, '_genesis_noindex', '1' );

            $updated_posts++;

        } elseif ( $target['type'] === 'term' ) {
            $term_id = $target['term_id'];
            if ( ! current_user_can( 'manage_categories' ) ) {
                $permission_denied++;
                continue;
            }

            // Yoast (term meta)
            update_term_meta( $term_id, 'wpseo_noindex', 'noindex' ); // Yoast commonly uses 'wpseo_noindex'
            // Rank Math (term meta)
            update_term_meta( $term_id, 'rank_math_robots', 'noindex' );
            // All in One SEO (term meta)
            update_term_meta( $term_id, 'aioseop_noindex', '1' );
            // The SEO Framework (term meta)
            update_term_meta( $term_id, '_genesis_noindex', '1' );

            $updated_terms++;
        }
    }

    $msg = array();
    if ( $updated_posts > 0 ) { $msg[] = intval( $updated_posts ) . ' post(s)'; }
    if ( $updated_terms > 0 ) { $msg[] = intval( $updated_terms ) . ' term(s)'; }
    if ( ! empty( $msg ) ) {
        echo '<div class="notice notice-success"><p>Noindex applied to ' . implode( ' and ', $msg ) . '.</p></div>';
    } else {
        echo '<div class="notice notice-error"><p>No items were updated. Check the URLs or ensure the items exist.</p></div>';
    }

    if ( ! empty( $not_found ) ) {
        echo '<div class="notice notice-warning"><p>Could not match ' . count( $not_found ) . ' URL(s). First few: ' . implode( ', ', array_slice( $not_found, 0, 5 ) ) . '</p></div>';
    }
    if ( $permission_denied > 0 ) {
        echo '<div class="notice notice-error"><p>Skipped ' . intval( $permission_denied ) . ' URL(s) due to insufficient permissions.</p></div>';
    }
}

/**
 * Unpublish posts/pages by URL (set to draft). Terms are skipped.
 */
function bdpbu_bulk_unpublish_posts() {
    if ( ! bdpbu_verify_nonce() ) {
        echo '<div class="notice notice-error"><p>Nonce verification failed. Please try again.</p></div>';
        return;
    }

    $url_list = bdpbu_get_url_list_from_post();
    if ( empty( $url_list ) ) {
        echo '<div class="notice notice-error"><p>No valid URLs provided.</p></div>';
        return;
    }

    $changed = 0; $already_draft = 0; $skipped_terms = 0; $not_found = array(); $errors = 0; $permission_denied = 0;

    foreach ( $url_list as $url ) {
        $target = bdpbu_resolve_url_target( $url );

        if ( ! $target ) {
            $not_found[] = esc_html( $url );
            continue;
        }

        if ( $target['type'] === 'term' ) {
            // Cannot unpublish a term
            $skipped_terms++;
            continue;
        }

        $post_id = $target['id'];
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            $permission_denied++;
            continue;
        }

        $current_status = get_post_status( $post_id );
        if ( 'draft' === $current_status ) {
            $already_draft++;
            continue;
        }

        $result = wp_update_post(
            array(
                'ID'          => $post_id,
                'post_status' => 'draft',
            ),
            true
        );

        if ( is_wp_error( $result ) ) {
            $errors++;
        } else {
            $changed++;
        }
    }

    echo '<div class="notice notice-success"><p>' . intval( $changed ) . ' post(s) set to draft.</p></div>';
    if ( $already_draft > 0 ) {
        echo '<div class="notice notice-info"><p>' . intval( $already_draft ) . ' posts were already draft.</p></div>';
    }
    if ( $skipped_terms > 0 ) {
        echo '<div class="notice notice-info"><p>Skipped ' . intval( $skipped_terms ) . ' category/tag URL(s) for unpublish.</p></div>';
    }
    if ( $errors > 0 ) {
        echo '<div class="notice notice-error"><p>Failed to update ' . intval( $errors ) . ' post(s).</p></div>';
    }
    if ( $permission_denied > 0 ) {
        echo '<div class="notice notice-error"><p>Skipped ' . intval( $permission_denied ) . ' URL(s) due to insufficient permissions.</p></div>';
    }
    if ( ! empty( $not_found ) ) {
        echo '<div class="notice notice-warning"><p>Could not match ' . count( $not_found ) . ' URL(s). First few: ' . implode( ', ', array_slice( $not_found, 0, 5 ) ) . '</p></div>';
    }
}

/**
 * Change category for posts by URL (removes all other categories).
 */
function bdpbu_bulk_change_category() {
    if ( ! bdpbu_verify_nonce() ) {
        echo '<div class="notice notice-error"><p>Nonce verification failed. Please try again.</p></div>';
        return;
    }

    $url_list = bdpbu_get_url_list_from_post();
    $new_category = isset( $_POST['new_category'] ) ? intval( $_POST['new_category'] ) : 0;

    if ( empty( $url_list ) || $new_category === 0 ) {
        echo '<div class="notice notice-error"><p>Please provide URLs and select a category.</p></div>';
        return;
    }

    $category_term = get_term( $new_category, 'category' );
    if ( ! $category_term || is_wp_error( $category_term ) ) {
        echo '<div class="notice notice-error"><p>The selected category is invalid.</p></div>';
        return;
    }

    $updated = 0; $skipped_terms = 0; $not_found = array(); $permission_denied = 0; $errors = 0;

    foreach ( $url_list as $url ) {
        $target = bdpbu_resolve_url_target( $url );

        if ( ! $target ) {
            $not_found[] = esc_html( $url );
            continue;
        }

        if ( $target['type'] === 'term' ) {
            $skipped_terms++;
            continue;
        }

        if ( ! current_user_can( 'edit_post', $target['id'] ) ) {
            $permission_denied++;
            continue;
        }

        $result = wp_set_post_categories( $target['id'], array( $new_category ) );
        if ( false === $result ) {
            $errors++;
        } else {
            $updated++;
        }
    }

    if ( $updated > 0 ) {
        echo '<div class="notice notice-success"><p>' . intval( $updated ) . ' post(s) moved to the selected category.</p></div>';
    } else {
        echo '<div class="notice notice-error"><p>No posts were updated. Check the URLs or ensure the posts exist.</p></div>';
    }
    if ( $skipped_terms > 0 ) {
        echo '<div class="notice notice-info"><p>Skipped ' . intval( $skipped_terms ) . ' category/tag URL(s) for category change.</p></div>';
    }
    if ( $permission_denied > 0 ) {
        echo '<div class="notice notice-error"><p>Skipped ' . intval( $permission_denied ) . ' URL(s) due to insufficient permissions.</p></div>';
    }
    if ( $errors > 0 ) {
        echo '<div class="notice notice-error"><p>Failed to change category for ' . intval( $errors ) . ' post(s).</p></div>';
    }
    if ( ! empty( $not_found ) ) {
        echo '<div class="notice notice-warning"><p>Could not match ' . count( $not_found ) . ' URL(s). First few: ' . implode( ', ', array_slice( $not_found, 0, 5 ) ) . '</p></div>';
    }
}
