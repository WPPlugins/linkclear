<?php
/**
 * Native WP-Admin UI under Tools -> LinkClear.
 *
 * @package LinkClear
 */

namespace LinkClear;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Tools -> LinkClear page and handles settings persistence.
 */
class Admin {

	/**
	 * Registers admin menu, assets, and settings handler.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_linkclear_save_settings', array( __CLASS__, 'handle_save_settings' ) );
	}

	/**
	 * Adds Tools -> LinkClear.
	 *
	 * @return void
	 */
	public static function register_menu() {
		add_management_page(
			__( 'LinkClear', 'linkclear' ),
			__( 'LinkClear', 'linkclear' ),
			'manage_options',
			'linkclear',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueues admin CSS and JS only on the LinkClear screen.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( 'tools_page_linkclear' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'linkclear-admin',
			LINKCLEAR_PLUGIN_URL . 'assets/admin.css',
			array(),
			LINKCLEAR_VERSION
		);

		wp_enqueue_script(
			'linkclear-admin',
			LINKCLEAR_PLUGIN_URL . 'assets/admin.js',
			array(),
			LINKCLEAR_VERSION,
			true
		);

		wp_localize_script(
			'linkclear-admin',
			'linkclearAdmin',
			array(
				'restUrl' => esc_url_raw( rest_url( Rest_Controller::REST_NAMESPACE ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'scanning'      => __( 'Scanning…', 'linkclear' ),
					'paused'        => __( 'Paused', 'linkclear' ),
					'complete'      => __( 'Scan complete.', 'linkclear' ),
					'confirmReset'  => __( 'Reset all scanned links and start fresh?', 'linkclear' ),
					'confirmUnlink' => __( 'Remove this link while keeping its anchor text?', 'linkclear' ),
					'errorGeneric'  => __( 'Request failed. Please try again.', 'linkclear' ),
				),
			)
		);
	}

	/**
	 * Handles settings form submission.
	 *
	 * @return void
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'linkclear' ) );
		}

		check_admin_referer( 'linkclear_save_settings' );

		$batch_size = isset( $_POST['linkclear_batch_size'] ) ? absint( $_POST['linkclear_batch_size'] ) : 8;
		$batch_size = max( 3, min( 15, $batch_size ) );

		$timeout = isset( $_POST['linkclear_timeout'] ) ? absint( $_POST['linkclear_timeout'] ) : 8;
		$timeout = max( 5, min( 15, $timeout ) );

		$check_images = ! empty( $_POST['linkclear_check_images'] ) ? 1 : 0;
		$cleanup      = ! empty( $_POST['linkclear_cleanup_on_uninstall'] ) ? 1 : 0;

		$valid_types = get_post_types( array( 'public' => true ), 'names' );
		unset( $valid_types['attachment'] );

		$submitted_types = isset( $_POST['linkclear_post_types'] ) && is_array( $_POST['linkclear_post_types'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['linkclear_post_types'] ) )
			: array();
		$post_types      = array_values( array_intersect( $submitted_types, array_keys( $valid_types ) ) );

		update_option( 'linkclear_batch_size', $batch_size );
		update_option( 'linkclear_timeout', $timeout );
		update_option( 'linkclear_check_images', $check_images );
		update_option( 'linkclear_post_types', $post_types );
		update_option( 'linkclear_cleanup_on_uninstall', $cleanup );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => 'linkclear',
					'tab'      => 'settings',
					'settings' => 'saved',
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	/**
	 * Renders the Tools -> LinkClear admin screen.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'linkclear' ) );
		}

		$tabs = array(
			'links'    => __( 'Link Triage', 'linkclear' ),
			'settings' => __( 'Settings', 'linkclear' ),
		);

		if ( ! defined( 'LINKCLEAR_PRO_VERSION' ) ) {
			$tabs['pro'] = __( 'Pro Features', 'linkclear' );
		}

		/**
		 * Filters the tabs displayed on Tools -> LinkClear.
		 *
		 * @param array<string, string> $tabs Tab slug => label.
		 */
		$tabs = apply_filters( 'linkclear_admin_tabs', $tabs );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'links';
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'links';
		}

		?>
		<div class="wrap linkclear-wrap">
			<h1><?php esc_html_e( 'LinkClear — Local Broken Link Checker', 'linkclear' ); ?></h1>

			<nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'LinkClear sections', 'linkclear' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'linkclear', 'tab' => $slug ), admin_url( 'tools.php' ) ) ); ?>"
						class="nav-tab <?php echo ( $active_tab === $slug ) ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="linkclear-tab-body">
				<?php
				if ( 'links' === $active_tab ) {
					self::render_links_tab();
				} elseif ( 'settings' === $active_tab ) {
					self::render_settings_tab();
				} elseif ( 'pro' === $active_tab && ! defined( 'LINKCLEAR_PRO_VERSION' ) ) {
					self::render_pro_tab();
				} else {
					/**
					 * Renders custom tabs added by extensions via linkclear_admin_tabs.
					 *
					 * @param string $active_tab Active tab slug.
					 */
					do_action( 'linkclear_render_admin_tab_' . $active_tab );
				}
				?>
			</div>

			<?php if ( ! defined( 'LINKCLEAR_PRO_VERSION' ) ) : ?>
				<p class="linkclear-footer-note">
					<?php esc_html_e( 'LinkClear runs 100% locally in WordPress with zero external cloud accounts.', 'linkclear' ); ?>
					<a href="https://www.artosstudio.com/linkclear/" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Explore LinkClear Pro', 'linkclear' ); ?>
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the Link Triage tab (summary cards, stepper, filters, list table, modal).
	 *
	 * @return void
	 */
	private static function render_links_tab() {
		$counts = Database::get_bucket_counts();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bucket = isset( $_GET['bucket'] ) ? sanitize_key( wp_unslash( $_GET['bucket'] ) ) : 'all';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$http_status = isset( $_GET['http_status'] ) ? sanitize_text_field( wp_unslash( $_GET['http_status'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_internal = isset( $_GET['is_internal'] ) ? sanitize_text_field( wp_unslash( $_GET['is_internal'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

		$query = Database::query_urls(
			array(
				'bucket'      => $bucket,
				'http_status' => $http_status,
				'is_internal' => $is_internal,
				'post_type'   => $post_type,
				'search'      => $search,
				'per_page'    => 20,
				'page'        => $paged,
			)
		);

		$url_ids     = wp_list_pluck( $query['items'], 'id' );
		$occurrences = Database::get_occurrences_for_urls( $url_ids );

		$cards = array(
			'broken'      => array(
				'label' => __( 'Confirmed Broken', 'linkclear' ),
				'desc'  => __( 'Dead page or unreachable host — edit URL or unlink', 'linkclear' ),
			),
			'bot_blocked' => array(
				'label' => __( 'Bot-Blocked', 'linkclear' ),
				'desc'  => __( 'Firewall blocked scanner — verify in browser first', 'linkclear' ),
			),
			'redirect'    => array(
				'label' => __( 'Redirects', 'linkclear' ),
				'desc'  => __( 'Forwards to another URL — check destination', 'linkclear' ),
			),
			'ok'          => array(
				'label' => __( 'OK', 'linkclear' ),
				'desc'  => __( 'Link responded normally', 'linkclear' ),
			),
			'ignored'     => array(
				'label' => __( 'Ignored', 'linkclear' ),
				'desc'  => __( 'Hidden from active triage', 'linkclear' ),
			),
			'pending'     => array(
				'label' => __( 'Pending', 'linkclear' ),
				'desc'  => __( 'Queued for the next scan batch', 'linkclear' ),
			),
		);
		?>

		<div class="linkclear-cards">
			<?php foreach ( $cards as $key => $card ) : ?>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'linkclear', 'tab' => 'links', 'bucket' => $key ), admin_url( 'tools.php' ) ) ); ?>"
					class="linkclear-card linkclear-card--<?php echo esc_attr( $key ); ?> <?php echo ( $bucket === $key ) ? 'is-active' : ''; ?>">
					<span class="linkclear-card__count" data-bucket-count="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( (string) $counts[ $key ] ); ?></span>
					<span class="linkclear-card__label"><?php echo esc_html( $card['label'] ); ?></span>
					<span class="linkclear-card__desc"><?php echo esc_html( $card['desc'] ); ?></span>
				</a>
			<?php endforeach; ?>
		</div>

		<div class="linkclear-stepper postbox">
			<div class="linkclear-stepper__controls">
				<button type="button" class="button button-primary" id="linkclear-start-scan"><?php esc_html_e( 'Start Scan', 'linkclear' ); ?></button>
				<button type="button" class="button" id="linkclear-pause-scan" disabled><?php esc_html_e( 'Pause', 'linkclear' ); ?></button>
				<button type="button" class="button linkclear-btn-danger" id="linkclear-reset-scan"><?php esc_html_e( 'Reset Scan', 'linkclear' ); ?></button>
				<span id="linkclear-scan-status" class="linkclear-scan-status"></span>
			</div>
			<div class="linkclear-progress" aria-hidden="true">
				<div class="linkclear-progress__bar" id="linkclear-progress-bar"></div>
			</div>
		</div>

		<details class="linkclear-help-guide">
			<summary><?php esc_html_e( 'What do these statuses & actions mean?', 'linkclear' ); ?></summary>
			<div class="linkclear-help-guide__body">
				<div class="linkclear-help-guide__col">
					<h4><?php esc_html_e( 'Status Buckets', 'linkclear' ); ?></h4>
					<ul>
						<li><strong><?php esc_html_e( 'Confirmed Broken:', 'linkclear' ); ?></strong> <?php esc_html_e( 'Pages returning 404/410 or unreachable servers (DNS, SSL, or timeout). Safe to fix or unlink.', 'linkclear' ); ?></li>
						<li><strong><?php esc_html_e( 'Bot-Blocked (403 / 429 / 503):', 'linkclear' ); ?></strong> <?php esc_html_e( 'Separated from broken links because site firewalls often block automated scanners even when the page is live for real visitors. Always open in a new tab before deleting.', 'linkclear' ); ?></li>
						<li><strong><?php esc_html_e( 'Redirects (301 / 302 / 307 / 308):', 'linkclear' ); ?></strong> <?php esc_html_e( 'Links that forward to another URL. Permanent (301/308) redirects can be updated to the final destination; temporary (302/307) redirects are usually fine as-is.', 'linkclear' ); ?></li>
					</ul>
				</div>
				<div class="linkclear-help-guide__col">
					<h4><?php esc_html_e( 'Row Actions', 'linkclear' ); ?></h4>
					<ul>
						<li><strong><?php esc_html_e( 'Edit URL:', 'linkclear' ); ?></strong> <?php esc_html_e( 'Safely updates the URL inside the post and preserves WordPress revisions for rollback.', 'linkclear' ); ?></li>
						<li><strong><?php esc_html_e( 'Unlink:', 'linkclear' ); ?></strong> <?php esc_html_e( 'Removes the broken <a> tag while keeping the visible anchor text intact.', 'linkclear' ); ?></li>
						<li><strong><?php esc_html_e( 'Ignore:', 'linkclear' ); ?></strong> <?php esc_html_e( 'Moves the URL out of active triage without editing your posts.', 'linkclear' ); ?></li>
						<li><strong><?php esc_html_e( 'Re-check:', 'linkclear' ); ?></strong> <?php esc_html_e( 'Tests the URL again immediately to confirm if it is back online.', 'linkclear' ); ?></li>
					</ul>
				</div>
			</div>
		</details>

		<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>" class="linkclear-filters">
			<input type="hidden" name="page" value="linkclear" />
			<input type="hidden" name="tab" value="links" />

			<select name="bucket">
				<option value="all" <?php selected( $bucket, 'all' ); ?>><?php esc_html_e( 'All Buckets', 'linkclear' ); ?></option>
				<?php foreach ( $cards as $key => $card ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $bucket, $key ); ?>><?php echo esc_html( $card['label'] ); ?></option>
				<?php endforeach; ?>
			</select>

			<select name="is_internal">
				<option value="" <?php selected( $is_internal, '' ); ?>><?php esc_html_e( 'Internal & External', 'linkclear' ); ?></option>
				<option value="1" <?php selected( $is_internal, '1' ); ?>><?php esc_html_e( 'Internal Only', 'linkclear' ); ?></option>
				<option value="0" <?php selected( $is_internal, '0' ); ?>><?php esc_html_e( 'External Only', 'linkclear' ); ?></option>
			</select>

			<input type="number" name="http_status" value="<?php echo esc_attr( $http_status ); ?>" placeholder="<?php esc_attr_e( 'HTTP Code', 'linkclear' ); ?>" class="small-text" min="100" max="599" />

			<?php
			$public_post_types = get_post_types( array( 'public' => true ), 'objects' );
			unset( $public_post_types['attachment'] );
			?>
			<select name="post_type">
				<option value="" <?php selected( $post_type, '' ); ?>><?php esc_html_e( 'All Post Types', 'linkclear' ); ?></option>
				<?php foreach ( $public_post_types as $pt_slug => $pt_obj ) : ?>
					<option value="<?php echo esc_attr( $pt_slug ); ?>" <?php selected( $post_type, $pt_slug ); ?>>
						<?php echo esc_html( ! empty( $pt_obj->labels->name ) ? $pt_obj->labels->name : $pt_slug ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search URL or anchor…', 'linkclear' ); ?>" />
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'linkclear' ); ?></button>
		</form>

		<?php if ( ! defined( 'LINKCLEAR_PRO_VERSION' ) ) : ?>
			<p class="linkclear-scope-note">
				<?php esc_html_e( 'Free scans Posts, Pages & all public Custom Post Types (post content). Need WooCommerce short descriptions, Menus, Widgets, ACF/post meta, scheduled digests, or bulk find & replace?', 'linkclear' ); ?>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'linkclear', 'tab' => 'pro' ), admin_url( 'tools.php' ) ) ); ?>">
					<?php esc_html_e( 'See Pro Features →', 'linkclear' ); ?>
				</a>
			</p>
		<?php endif; ?>

		<table class="wp-list-table widefat fixed striped linkclear-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'URL', 'linkclear' ); ?></th>
					<th scope="col" class="column-status"><?php esc_html_e( 'Status', 'linkclear' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Found In', 'linkclear' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'linkclear' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $query['items'] ) ) : ?>
					<tr>
						<td colspan="4"><?php esc_html_e( 'No URLs match the current filter. Click "Start Scan" above to scan your content.', 'linkclear' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $query['items'] as $url_row ) : ?>
						<?php $url_occs = $occurrences[ (int) $url_row->id ] ?? array(); ?>
						<tr data-url-id="<?php echo esc_attr( (string) $url_row->id ); ?>">
							<td>
								<strong><a href="<?php echo esc_url( $url_row->url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $url_row->url ); ?></a></strong>
								<?php if ( ! empty( $url_row->final_url ) ) : ?>
									<div class="linkclear-meta">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: redirect hop count, 2: destination URL */
												__( 'Redirects (%1$d hops) → %2$s', 'linkclear' ),
												(int) $url_row->redirect_count,
												$url_row->final_url
											)
										);
										?>
									</div>
								<?php elseif ( ! empty( $url_row->error_code ) ) : ?>
									<div class="linkclear-meta"><?php echo esc_html( $url_row->error_code ); ?></div>
								<?php endif; ?>
							</td>
							<td>
								<span class="linkclear-badge linkclear-badge--<?php echo esc_attr( $url_row->bucket ); ?>">
									<?php echo esc_html( strtoupper( str_replace( '_', ' ', $url_row->bucket ) ) ); ?>
									<?php if ( ! is_null( $url_row->http_status ) ) : ?>
										(<?php echo esc_html( (string) $url_row->http_status ); ?>)
									<?php endif; ?>
								</span>
								<div class="linkclear-status-explain">
									<?php echo esc_html( self::get_status_explanation( $url_row ) ); ?>
								</div>
								<?php if ( 'bot_blocked' === $url_row->bucket ) : ?>
									<div class="linkclear-meta">
										<a href="<?php echo esc_url( $url_row->url ); ?>" target="_blank" rel="noopener noreferrer">
											<?php esc_html_e( 'Open in New Tab to Verify ↗', 'linkclear' ); ?>
										</a>
									</div>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( empty( $url_occs ) ) : ?>
									<span class="linkclear-meta"><?php esc_html_e( '—', 'linkclear' ); ?></span>
								<?php else : ?>
									<ul class="linkclear-occ-list">
										<?php foreach ( $url_occs as $occ ) : ?>
											<li>
												<a href="<?php echo esc_url( get_edit_post_link( (int) $occ->object_id ) ?: '#' ); ?>">
													<?php echo esc_html( get_the_title( (int) $occ->object_id ) ?: '#' . $occ->object_id ); ?>
												</a>
												<?php if ( '' !== $occ->anchor_text ) : ?>
													<span class="linkclear-meta">(“<?php echo esc_html( $occ->anchor_text ); ?>”)</span>
												<?php endif; ?>
												<span class="linkclear-occ-actions">
													<button type="button" class="button-link linkclear-action-edit"
														title="<?php esc_attr_e( 'Replace this URL in the post (keeps a WordPress revision)', 'linkclear' ); ?>"
														data-post-id="<?php echo esc_attr( (string) $occ->object_id ); ?>"
														data-old-url="<?php echo esc_attr( $occ->raw_url ); ?>">
														<?php esc_html_e( 'Edit URL', 'linkclear' ); ?>
													</button> |
													<button type="button" class="button-link linkclear-action-unlink"
														title="<?php esc_attr_e( 'Remove the <a> link tag while keeping the visible anchor text', 'linkclear' ); ?>"
														data-post-id="<?php echo esc_attr( (string) $occ->object_id ); ?>"
														data-old-url="<?php echo esc_attr( $occ->raw_url ); ?>">
														<?php esc_html_e( 'Unlink', 'linkclear' ); ?>
													</button>
												</span>
											</li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>
							</td>
							<td>
								<button type="button" class="button button-small linkclear-action-recheck"
									title="<?php esc_attr_e( 'Test this URL again right now', 'linkclear' ); ?>"
									data-url-id="<?php echo esc_attr( (string) $url_row->id ); ?>">
									<?php esc_html_e( 'Re-check', 'linkclear' ); ?>
								</button>
								<button type="button" class="button button-small linkclear-action-ignore"
									title="<?php echo ( 'ignored' === $url_row->bucket ) ? esc_attr__( 'Restore this URL to active triage', 'linkclear' ) : esc_attr__( 'Hide this URL from active triage without editing posts', 'linkclear' ); ?>"
									data-url-id="<?php echo esc_attr( (string) $url_row->id ); ?>">
									<?php echo ( 'ignored' === $url_row->bucket ) ? esc_html__( 'Unignore', 'linkclear' ) : esc_html__( 'Ignore', 'linkclear' ); ?>
								</button>
								<?php
								/**
								 * Filters extra row actions for a URL in the LinkClear triage table.
								 *
								 * @param string $extra_html  HTML string of extra actions.
								 * @param object $url_row     URL database row.
								 * @param array  $url_occs    Occurrences for this URL.
								 */
								echo wp_kses_post( apply_filters( 'linkclear_row_actions', '', $url_row, $url_occs ) );
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>

		<?php
		$total_pages = (int) ceil( $query['total'] / 20 );
		if ( $total_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $total_pages,
					)
				)
			);
			echo '</div></div>';
		}
		?>

		<div id="linkclear-edit-modal" class="linkclear-modal" hidden>
			<div class="linkclear-modal__dialog">
				<h2><?php esc_html_e( 'Edit URL in Post', 'linkclear' ); ?></h2>
				<input type="hidden" id="linkclear-modal-post-id" value="" />
				<input type="hidden" id="linkclear-modal-old-url" value="" />
				<p>
					<label for="linkclear-modal-new-url"><?php esc_html_e( 'New URL:', 'linkclear' ); ?></label>
					<input type="url" id="linkclear-modal-new-url" class="large-text" />
				</p>
				<p class="description linkclear-modal__note">
					<?php esc_html_e( 'Updates the URL in this post and keeps a WordPress revision for safe rollback.', 'linkclear' ); ?>
				</p>
				<p class="linkclear-modal__actions">
					<button type="button" class="button button-primary" id="linkclear-modal-save"><?php esc_html_e( 'Update Post', 'linkclear' ); ?></button>
					<button type="button" class="button" id="linkclear-modal-cancel"><?php esc_html_e( 'Cancel', 'linkclear' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the Settings tab.
	 *
	 * @return void
	 */
	private static function render_settings_tab() {
		$batch_size        = (int) get_option( 'linkclear_batch_size', 8 );
		$timeout           = (int) get_option( 'linkclear_timeout', 8 );
		$check_images      = (bool) get_option( 'linkclear_check_images', true );
		$cleanup           = (bool) get_option( 'linkclear_cleanup_on_uninstall', false );
		$public_post_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $public_post_types['attachment'] );
		$saved_post_types  = get_option( 'linkclear_post_types', false );
		$active_post_types = is_array( $saved_post_types ) ? $saved_post_types : array_keys( $public_post_types );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['settings'] ) && 'saved' === $_GET['settings'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'linkclear' ) . '</p></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="linkclear-settings-form">
			<input type="hidden" name="action" value="linkclear_save_settings" />
			<?php wp_nonce_field( 'linkclear_save_settings' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="linkclear_batch_size"><?php esc_html_e( 'URLs per Batch Tick', 'linkclear' ); ?></label></th>
					<td>
						<input type="number" id="linkclear_batch_size" name="linkclear_batch_size" value="<?php echo esc_attr( (string) $batch_size ); ?>" min="3" max="15" class="small-text" />
						<p class="description"><?php esc_html_e( 'Between 3 and 15 unique URLs per micro-batch (default: 8). Lower values are gentler on shared hosting.', 'linkclear' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="linkclear_timeout"><?php esc_html_e( 'HTTP Timeout (seconds)', 'linkclear' ); ?></label></th>
					<td>
						<input type="number" id="linkclear_timeout" name="linkclear_timeout" value="<?php echo esc_attr( (string) $timeout ); ?>" min="5" max="15" class="small-text" />
						<p class="description"><?php esc_html_e( 'Between 5 and 15 seconds per HTTP check (default: 8).', 'linkclear' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Post Types to Scan', 'linkclear' ); ?></th>
					<td>
						<fieldset>
							<?php foreach ( $public_post_types as $pt_slug => $pt_obj ) : ?>
								<label style="display:block; margin-bottom:4px;">
									<input type="checkbox" name="linkclear_post_types[]" value="<?php echo esc_attr( $pt_slug ); ?>" <?php checked( in_array( $pt_slug, $active_post_types, true ) ); ?> />
									<?php echo esc_html( ! empty( $pt_obj->labels->name ) ? $pt_obj->labels->name : $pt_slug ); ?>
									<code>(<?php echo esc_html( $pt_slug ); ?>)</code>
								</label>
							<?php endforeach; ?>
						</fieldset>
						<p class="description"><?php esc_html_e( 'All public post types (Posts, Pages, and Custom Post Types) are enabled by default.', 'linkclear' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Check Image Sources', 'linkclear' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="linkclear_check_images" value="1" <?php checked( $check_images ); ?> />
							<?php esc_html_e( 'Scan <img src> tags in addition to <a href> links', 'linkclear' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Clean Uninstall', 'linkclear' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="linkclear_cleanup_on_uninstall" value="1" <?php checked( $cleanup ); ?> />
							<?php esc_html_e( 'Delete all LinkClear database tables and settings when the plugin is uninstalled', 'linkclear' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Settings', 'linkclear' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Returns a plain-English 1-line explanation for a scanned URL row.
	 *
	 * @param object $url_row Database row from linkclear_urls.
	 * @return string
	 */
	public static function get_status_explanation( $url_row ) {
		$bucket     = isset( $url_row->bucket ) ? (string) $url_row->bucket : 'pending';
		$code       = isset( $url_row->http_status ) && ! is_null( $url_row->http_status ) ? (int) $url_row->http_status : 0;
		$error_code = isset( $url_row->error_code ) ? (string) $url_row->error_code : '';

		if ( 'pending' === $bucket ) {
			return __( 'Waiting to be checked in the next scan batch.', 'linkclear' );
		}

		if ( 'ok' === $bucket ) {
			return __( 'Working normally (HTTP 2xx).', 'linkclear' );
		}

		if ( 'ignored' === $bucket ) {
			return __( 'Hidden from active triage — click Unignore to restore.', 'linkclear' );
		}

		if ( 'bot_blocked' === $bucket || in_array( $code, array( 403, 429, 503 ), true ) ) {
			return __( 'Site firewall blocked automated checks. Link is often still live — open in a new tab to verify.', 'linkclear' );
		}

		if ( 404 === $code ) {
			return __( 'Page not found on target server — update the URL or unlink.', 'linkclear' );
		}

		if ( 410 === $code ) {
			return __( 'Page permanently removed — unlink or replace.', 'linkclear' );
		}

		if ( '' !== $error_code ) {
			return __( 'Could not reach server (DNS, SSL, or timeout) — try Re-check or open in browser.', 'linkclear' );
		}

		if ( 'redirect' === $bucket ) {
			if ( in_array( $code, array( 301, 308 ), true ) ) {
				return __( 'Permanent redirect — consider updating to the final URL.', 'linkclear' );
			}
			if ( in_array( $code, array( 302, 307 ), true ) ) {
				return __( 'Temporary redirect — usually safe to leave as-is.', 'linkclear' );
			}
			return __( 'Forwards to another URL — check destination.', 'linkclear' );
		}

		return __( 'Target returned an error — update the URL or unlink.', 'linkclear' );
	}

	/**
	 * Renders the Pro Features tab (shown only when Pro companion plugin is not active).
	 *
	 * @return void
	 */
	private static function render_pro_tab() {
		$features = array(
			array(
				'icon'    => 'dashicons-admin-plugins',
				'title'   => __( 'Deep Non-Content Extractors', 'linkclear' ),
				'desc'    => __( 'Scan links stored outside standard post content across your site.', 'linkclear' ),
				'bullets' => array(
					__( 'Navigation Menus & Classic/Block Widgets', 'linkclear' ),
					__( 'WooCommerce short descriptions & post excerpts', 'linkclear' ),
					__( 'ACF & custom post meta URL fields', 'linkclear' ),
				),
			),
			array(
				'icon'    => 'dashicons-search',
				'title'   => __( 'Dry-Run Bulk Find & Replace', 'linkclear' ),
				'desc'    => __( 'Update old partner domains or moved URLs across your entire site safely.', 'linkclear' ),
				'bullets' => array(
					__( 'Preview exact post & occurrence counts first', 'linkclear' ),
					__( 'Commit updates with full WordPress revisions', 'linkclear' ),
				),
			),
			array(
				'icon'    => 'dashicons-randomize',
				'title'   => __( '301 Redirect Map & Chain Flattener', 'linkclear' ),
				'desc'    => __( 'Clean up redirect chains and preserve SEO equity on retired URLs.', 'linkclear' ),
				'bullets' => array(
					__( 'Built-in 301 redirect rules without extra plugins', 'linkclear' ),
					__( '1-click multi-hop redirect chain flattener', 'linkclear' ),
				),
			),
			array(
				'icon'    => 'dashicons-email-alt',
				'title'   => __( 'Scheduled Scans & Digests', 'linkclear' ),
				'desc'    => __( 'Stay ahead of link rot automatically without noisy false-alarm emails.', 'linkclear' ),
				'bullets' => array(
					__( 'Daily or weekly background WP-Cron scans', 'linkclear' ),
					__( 'New-broken-only Email, Slack, or Discord alerts', 'linkclear' ),
				),
			),
			array(
				'icon'    => 'dashicons-media-spreadsheet',
				'title'   => __( 'Agency CSV & Client Reports', 'linkclear' ),
				'desc'    => __( 'Deliver clean, client-ready link health audits in seconds.', 'linkclear' ),
				'bullets' => array(
					__( 'RFC-4180 CSV exports (All or Broken Only)', 'linkclear' ),
					__( 'Printable HTML client summary reports', 'linkclear' ),
				),
			),
		);

		$plans = array(
			array(
				'name'     => __( 'Pro Single', 'linkclear' ),
				'price'    => '$29',
				'period'   => __( '/ year', 'linkclear' ),
				'desc'     => __( '1 WordPress site • All Pro tools & 1 year of updates + support.', 'linkclear' ),
				'featured' => false,
			),
			array(
				'name'     => __( 'Pro Studio', 'linkclear' ),
				'price'    => '$59',
				'period'   => __( '/ year', 'linkclear' ),
				'desc'     => __( 'Up to 5 sites • Ideal for growing businesses & multi-site owners.', 'linkclear' ),
				'featured' => false,
			),
			array(
				'name'     => __( 'Pro Agency Lifetime', 'linkclear' ),
				'price'    => '$119',
				'period'   => __( 'one-time', 'linkclear' ),
				'desc'     => __( 'Up to 100 client sites • Pay once, no recurring renewal.', 'linkclear' ),
				'featured' => true,
			),
		);
		?>
		<div class="linkclear-pro-wrap">
			<div class="linkclear-pro-hero">
				<span class="linkclear-pro-eyebrow"><?php esc_html_e( 'LinkClear Pro', 'linkclear' ); ?></span>
				<h2><?php esc_html_e( 'Upgrade to Deep Site Scanning & One-Click Remediation', 'linkclear' ); ?></h2>
				<p class="linkclear-pro-hero__lead">
					<?php esc_html_e( 'Keep LinkClear’s lightweight, 100% local WordPress architecture while unlocking Navigation Menus, Widgets, WooCommerce short descriptions & ACF/post meta scanning, dry-run bulk find & replace, 301 redirect management, and automated alerts.', 'linkclear' ); ?>
				</p>

				<div class="linkclear-pro-pricing-grid">
					<?php foreach ( $plans as $plan ) : ?>
						<div class="linkclear-pro-plan <?php echo $plan['featured'] ? 'linkclear-pro-plan--featured' : ''; ?>">
							<div class="linkclear-pro-plan__header">
								<span class="linkclear-pro-plan__name"><?php echo esc_html( $plan['name'] ); ?></span>
								<?php if ( $plan['featured'] ) : ?>
									<span class="linkclear-pro-plan__badge"><?php esc_html_e( 'Most Popular', 'linkclear' ); ?></span>
								<?php endif; ?>
							</div>
							<div class="linkclear-pro-plan__price">
								<?php echo esc_html( $plan['price'] ); ?> <span><?php echo esc_html( $plan['period'] ); ?></span>
							</div>
							<div class="linkclear-pro-plan__desc"><?php echo esc_html( $plan['desc'] ); ?></div>
						</div>
					<?php endforeach; ?>
				</div>

				<p class="linkclear-pro-refund">
					<?php esc_html_e( 'Every plan is backed by a 14-day no-questions-asked refund policy.', 'linkclear' ); ?>
				</p>
				<p class="linkclear-pro-cta">
					<a href="https://www.artosstudio.com/linkclear/#pricing" target="_blank" rel="noopener noreferrer" class="button button-primary button-hero">
						<?php esc_html_e( 'View Plans & Upgrade →', 'linkclear' ); ?>
					</a>
				</p>
			</div>

			<h3 class="linkclear-section-heading"><?php esc_html_e( 'What LinkClear Pro Unlocks', 'linkclear' ); ?></h3>
			<div class="linkclear-pro-cards">
				<?php foreach ( $features as $feature ) : ?>
					<div class="linkclear-pro-card">
						<h4 class="linkclear-pro-card__title">
							<span class="dashicons <?php echo esc_attr( $feature['icon'] ); ?>" aria-hidden="true"></span>
							<?php echo esc_html( $feature['title'] ); ?>
						</h4>
						<p><?php echo esc_html( $feature['desc'] ); ?></p>
						<ul>
							<?php foreach ( $feature['bullets'] as $bullet ) : ?>
								<li><?php echo esc_html( $bullet ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="linkclear-pro-panel">
				<h3><?php esc_html_e( 'Free vs. Pro at a Glance', 'linkclear' ); ?></h3>
				<table class="widefat striped linkclear-compare-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Capability', 'linkclear' ); ?></th>
							<th scope="col"><?php esc_html_e( 'LinkClear Free', 'linkclear' ); ?></th>
							<th scope="col"><?php esc_html_e( 'LinkClear Pro', 'linkclear' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td><?php esc_html_e( '100% Local Scanning & False-Positive Protection (403/429)', 'linkclear' ); ?></td>
							<td><?php esc_html_e( 'Included', 'linkclear' ); ?></td>
							<td><?php esc_html_e( 'Included', 'linkclear' ); ?></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'Inline Edit URL (with Revisions) & Safe Unlink', 'linkclear' ); ?></td>
							<td><?php esc_html_e( 'Included', 'linkclear' ); ?></td>
							<td><?php esc_html_e( 'Included', 'linkclear' ); ?></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'Scan Scope', 'linkclear' ); ?></td>
							<td><?php esc_html_e( 'Posts, Pages & all public Custom Post Types (post content)', 'linkclear' ); ?></td>
							<td><strong><?php esc_html_e( 'Everything in Free + Menus, Widgets, WooCommerce Short Descriptions, Excerpts & ACF / Post Meta', 'linkclear' ); ?></strong></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'Dry-Run Bulk Find & Replace', 'linkclear' ); ?></td>
							<td><?php esc_html_e( '—', 'linkclear' ); ?></td>
							<td><strong><?php esc_html_e( 'Included', 'linkclear' ); ?></strong></td>
						</tr>
						<tr>
							<td><?php esc_html_e( '301 Redirect Map & 1-Click Chain Flattener', 'linkclear' ); ?></td>
							<td><?php esc_html_e( '—', 'linkclear' ); ?></td>
							<td><strong><?php esc_html_e( 'Included', 'linkclear' ); ?></strong></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'Scheduled Scans + Email / Slack / Discord Digests', 'linkclear' ); ?></td>
							<td><?php esc_html_e( '—', 'linkclear' ); ?></td>
							<td><strong><?php esc_html_e( 'Included', 'linkclear' ); ?></strong></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'CSV Exports & Printable Client Reports', 'linkclear' ); ?></td>
							<td><?php esc_html_e( '—', 'linkclear' ); ?></td>
							<td><strong><?php esc_html_e( 'Included', 'linkclear' ); ?></strong></td>
						</tr>
					</tbody>
				</table>
			</div>

			<div class="linkclear-pro-steps">
				<h3><?php esc_html_e( 'How Upgrading Works (3 Simple Steps)', 'linkclear' ); ?></h3>
				<ol>
					<li><strong><?php esc_html_e( 'Pick a plan:', 'linkclear' ); ?></strong> <?php esc_html_e( 'Choose Single, Studio, or Agency Lifetime on artosstudio.com/linkclear/.', 'linkclear' ); ?></li>
					<li><strong><?php esc_html_e( 'Download & copy key:', 'linkclear' ); ?></strong> <?php esc_html_e( 'After checkout, download the LinkClear Pro companion plugin (.zip) and copy your activation key from your confirmation email or screen.', 'linkclear' ); ?></li>
					<li><strong><?php esc_html_e( 'Upload & activate:', 'linkclear' ); ?></strong> <?php esc_html_e( 'In WordPress, go to Plugins → Add New → Upload Plugin, activate the companion plugin alongside LinkClear Free, and paste your key under Tools → LinkClear → License.', 'linkclear' ); ?></li>
				</ol>
			</div>
		</div>
		<?php
	}
}
