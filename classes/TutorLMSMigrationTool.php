<?php
/**
 * Tutor Migration Tool
 *
 * @package TutorLMSMigrationTool
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class TutorLMSMigrationTool
 */
final class TutorLMSMigrationTool {

	/**
	 * The single instance of the class.
	 *
	 * @var self
	 *
	 * @since 1.2.0
	 */
	protected static $_instance = null;

	/**
	 * Classes
	 *
	 * @since 1.0.0
	 *
	 * @var array
	 */
	protected $classes = array();

	/**
	 * Get class instance
	 *
	 * @return TutorLMSMigrationTool|null
	 */
	public static function instance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Register hook and dependencies.
	 */
	public function __construct() {
		add_action( 'plugins_loaded', array( $this, 'init' ), 9 );
	}

	/**
	 * Initialize all the scripts
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function init() {
		$has_req_version = version_compare( TUTOR_VERSION, TLMT_TUTOR_CORE_REQ_VERSION, '>=' );

		include_once ABSPATH . 'wp-admin/includes/plugin.php';

		$this->load_assets();
		add_filter( 'plugin_action_links_' . plugin_basename( TLMT_FILE ), array( $this, 'plugin_action_links' ) );

		if ( $has_req_version ) {
			if ( $this->check_installed() ) {
				$this->used_classes();
				$this->classes_initialize();
			} else {
				add_action( 'wp_ajax_install_tutor_plugin', array( $this, 'install_tutor_plugin' ) );
				add_action( 'admin_action_activate_tutor_free', array( $this, 'activate_tutor_free' ) );
			}
		} else {
			add_action( 'admin_notices', array( $this, 'check_if_ld_lp_is_activated' ) );
			add_action( 'admin_notices', array( $this, 'free_plugin_installed_but_inactive_notice' ) );
		}
	}

	/**
	 * Check LearnDash and LearnPress is activated.
	 *
	 * @return void
	 */
	public function check_if_ld_lp_is_activated() {

		if ( defined( 'LEARNPRESS_VERSION' ) && defined( 'LEARNDASH_VERSION' ) ) {

			$class   = 'notice notice-error';
			$message = __( 'For the migration to work properly, please ensure only the LMS plugin you want to migrate from and Tutor LMS is active. Deactivate all other LMS plugins.', 'sample-text-domain' );

			if ( isset( $_GET['page'] ) && 'tutor-tools' === $_GET['page'] ) {
				printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
			}
		}
	}

	/**
	 * Tutor plugin installation check.
	 *
	 * @return bool
	 */
	public function check_installed() {
		return true;
	}

	/**
	 * Plugin inactive notice.
	 *
	 * @return void
	 */
	public function free_plugin_installed_but_inactive_notice() {
		$has_req_version = version_compare( TUTOR_VERSION, TLMT_TUTOR_CORE_REQ_VERSION, '>=' );
		if ( $has_req_version ) {
			return;
		}
		?>
		<div class="notice notice-error tutor-install-notice">
			<div class="tutor-install-notice-inner">
				<div class="tutor-install-notice-icon">
					<img src="<?php echo esc_attr( TLMT_URL . 'assets/img/tutor-logo.jpg' ); ?>" alt="<?php esc_attr_e( 'Tutor Logo', 'tutor-lms-migration-tool' ); ?>">
				</div>
				<div class="tutor-install-notice-content">
					<h2><?php esc_html_e( 'Thanks for using Tutor LMS - Migration Tool', 'tutor-lms-migration-tool' ); ?></h2>
					<p><?php echo sprintf( __( 'You must have <a href="%s" target="_blank">Tutor LMS version >= %s</a> installed and activated on this website in order to use Tutor LMS - Migration Tool.', 'tutor-lms-migration-tool' ), esc_url( 'https://wordpress.org/plugins/tutor/' ), TLMT_TUTOR_CORE_REQ_VERSION );//phpcs:ignore ?></p>
					<a href="https://www.themeum.com/product/tutor-lms/" target="_blank"><?php esc_html_e( 'Learn more about Tutor', 'tutor-lms-migration-tool' ); ?></a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Plugin not installed notice
	 *
	 * @return void
	 */
	public function free_plugin_not_installed() {
		?>
		<div class="notice notice-error tutor-install-notice">
			<div class="tutor-install-notice-inner">
				<div class="tutor-install-notice-icon">
					<img src="<?php echo esc_attr( TLMT_URL . 'assets/img/tutor-logo.jpg' ); ?>" alt="<?php esc_attr_e( 'Tutor Logo', 'tutor-lms-migration-tool' ); ?>">
				</div>
				<div class="tutor-install-notice-content">
					<h2><?php esc_html_e( 'Thanks for using Tutor LMS - Migration Tool', 'tutor-lms-migration-tool' ); ?></h2>
					<p><?php echo sprintf( __( 'You must have <a href="%s" target="_blank">Tutor LMS version >= %s</a> installed and activated on this website in order to use Tutor LMS - Migration Tool.', 'tutor-lms-migration-tool' ), esc_url( 'https://wordpress.org/plugins/tutor/' ), TLMT_TUTOR_CORE_REQ_VERSION );//phpcs:ignore ?></p>
					<a href="https://www.themeum.com/product/tutor-lms/" target="_blank"><?php esc_html_e( 'Learn more about Tutor', 'tutor-lms-migration-tool' ); ?></a>
				</div>
				<div class="tutor-install-notice-button">
					<a class="install-tutor-button button button-primary" data-slug="tutor" href="<?php echo esc_url( add_query_arg( array( 'action' => 'install_tutor_plugin' ), admin_url() ) ); ?>"><?php esc_html_e( 'Install Tutor LMS', 'tutor-lms-migration-tool' ); ?></a>
				</div>
			</div>
			<div id="tutor_install_msg"></div>
		</div>
		<?php
	}

	/**
	 * Active tutor free plugin
	 *
	 * @return void
	 */
	public function activate_tutor_free() {
		activate_plugin( 'tutor/tutor.php' );
	}

	/**
	 * Install tutor plugin.
	 *
	 * @return void
	 */
	public function install_tutor_plugin() {
		include ABSPATH . 'wp-admin/includes/plugin-install.php';
		include ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( ! class_exists( 'Plugin_Upgrader' ) ) {
			include ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
		}
		if ( ! class_exists( 'Plugin_Installer_Skin' ) ) {
			include ABSPATH . 'wp-admin/includes/class-plugin-installer-skin.php';
		}

		$plugin = 'tutor';

		$api = plugins_api(
			'plugin_information',
			array(
				'slug'   => $plugin,
				'fields' => array(
					'short_description' => false,
					'sections'          => false,
					'requires'          => false,
					'rating'            => false,
					'ratings'           => false,
					'downloaded'        => false,
					'last_updated'      => false,
					'added'             => false,
					'tags'              => false,
					'compatibility'     => false,
					'homepage'          => false,
					'donate_link'       => false,
				),
			)
		);

		if ( is_wp_error( $api ) ) {
			wp_die( esc_html( $api->get_error_message() ) );
		}

		/* translators: %s: plugin name */
		$title = sprintf( __( 'Installing Plugin: %s' ), $api->name . ' ' . $api->version );
		$nonce = 'install-plugin_' . $plugin;
		$url   = 'update.php?action=install-plugin&plugin=' . urlencode( $plugin );

		$upgrader = new \Plugin_Upgrader( new \Plugin_Installer_Skin( compact( 'title', 'url', 'nonce', 'plugin', 'api' ) ) );
		$upgrader->install( $api->download_link );
		die();
	}

	/**
	 * Used classed.
	 *
	 * @return void
	 */
	public function used_classes() {
		$this->classes[] = 'LPtoTutorMigration';
		$this->classes[] = 'LDtoTutorMigration';
		if ( is_plugin_active( 'lifterlms/lifterlms.php' ) ) {
			$this->classes[] = 'LIFtoTutorMigration';
		}
		if ( is_plugin_active( 'sensei-lms/sensei-lms.php' ) || class_exists( 'Sensei_Main' ) || defined( 'SENSEI_LMS_VERSION' ) ) {
			$this->classes[] = 'SenseiToTutorMigration';
		}
		if ( \Themeum\TutorLMSMigrationTool\MasteriyoMigration\Helper::is_masteriyo_active() ) {
			$this->classes[] = 'MasteriyoToTutorMigration';
		}
	}

	/**
	 * Initialize Classes
	 *
	 * @since v.1.0.0
	 */
	public function classes_initialize() {
		$classes = $this->classes;

		if ( is_array( $classes ) && count( $classes ) ) {
			foreach ( $classes as $class ) {
				new $class();
			}
		}
	}

	/**
	 * Load assets.
	 *
	 * @return void
	 */
	public function load_assets() {
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
	}

	/**
	 * Enqueue admin scripts.
	 *
	 * @return void
	 */
	public function admin_scripts() {
		wp_enqueue_style( 'tlmt-admin', TLMT_URL . 'assets/css/admin.css', array(), TLMT_VERSION );
		if ( function_exists( 'tutils' ) ) {
			wp_enqueue_script( 'tlmt-admin', TLMT_URL . 'assets/js/admin.js', array( 'jquery', 'tutor-admin', 'wp-i18n' ), filemtime( TLMT_PATH . 'assets/js/admin.js' ), true );
		} else {
			wp_enqueue_script( 'tlmt-admin', TLMT_URL . 'assets/js/admin.js', array( 'jquery', 'wp-i18n' ), filemtime( TLMT_PATH . 'assets/js/admin.js' ), true );
		}
	}

	/**
	 * Plugin action links.
	 *
	 * @param array $actions actions.
	 *
	 * @return array
	 */
	public function plugin_action_links( $actions ) {
		if ( defined( 'LP_PLUGIN_FILE' ) ) {
			$actions['settings'] = '<a href="admin.php?page=tutor-tools&sub_page=migration_lp">' . __( 'Settings', 'tutor-lms-migration-tool' ) . '</a>';
		} elseif ( defined( 'LEARNDASH_VERSION' ) ) {
			$actions['settings'] = '<a href="admin.php?page=tutor-tools&sub_page=migration_ld">' . __( 'Settings', 'tutor-lms-migration-tool' ) . '</a>';
		} elseif ( defined( 'LLMS_VERSION' ) ) {
			$actions['settings'] = '<a href="admin.php?page=tutor-tools&sub_page=migration_lif">' . __( 'Settings', 'tutor-lms-migration-tool' ) . '</a>';
		} elseif ( defined( 'SENSEI_LMS_VERSION' ) || class_exists( 'Sensei_Main' ) ) {
			$actions['settings'] = '<a href="admin.php?page=tutor-tools&sub_page=migration_sensei">' . __( 'Settings', 'tutor-lms-migration-tool' ) . '</a>';
		} elseif ( defined( 'MASTERIYO_VERSION' ) ) {
			$actions['settings'] = '<a href="admin.php?page=tutor-tools&sub_page=migration_masteriyo">' . __( 'Settings', 'tutor-lms-migration-tool' ) . '</a>';
		} else {
			$actions['settings'] = '<a href="admin.php?page=tutor-tools&sub_page=tutor_pages">' . __( 'Settings', 'tutor-lms-migration-tool' ) . '</a>';
		}
		return $actions;
	}

}
