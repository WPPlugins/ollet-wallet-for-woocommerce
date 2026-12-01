<?php
/**
 * Customers list table.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Admin;

use OlletWalletForWooCommerce\Accounts\Account;
use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Support\Format;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists wallets with search, status views, sorting and pagination.
 *
 * @since 1.0.0
 */
final class CustomersTable extends \WP_List_Table {

	/**
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $accounts;

	/**
	 * Currency registry.
	 *
	 * @var CurrencyRegistry
	 */
	private CurrencyRegistry $currencies;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param AccountRepository $accounts   Account repository.
	 * @param CurrencyRegistry  $currencies Currency registry.
	 */
	public function __construct( AccountRepository $accounts, CurrencyRegistry $currencies ) {
		$this->accounts   = $accounts;
		$this->currencies = $currencies;
		parent::__construct(
			array(
				'singular' => 'wallet',
				'plural'   => 'wallets',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @since 1.0.0
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'customer' => __( 'Customer', 'ollet-wallet-for-woocommerce' ),
			'balance'  => __( 'Balance', 'ollet-wallet-for-woocommerce' ),
			'held'     => __( 'Reserved', 'ollet-wallet-for-woocommerce' ),
			'status'   => __( 'Status', 'ollet-wallet-for-woocommerce' ),
			'updated'  => __( 'Last activity', 'ollet-wallet-for-woocommerce' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @since 1.0.0
	 * @return array<string, array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'customer' => array( 'user', false ),
			'balance'  => array( 'balance', true ),
			'held'     => array( 'held', true ),
			'updated'  => array( 'updated', true ),
		);
	}

	/**
	 * Status views.
	 *
	 * @since 1.0.0
	 * @return array<string, string>
	 */
	protected function get_views() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$labels  = array(
			''                     => __( 'All', 'ollet-wallet-for-woocommerce' ),
			Account::STATUS_ACTIVE => __( 'Active', 'ollet-wallet-for-woocommerce' ),
			Account::STATUS_LOCKED => __( 'Locked', 'ollet-wallet-for-woocommerce' ),
			Account::STATUS_CLOSED => __( 'Closed', 'ollet-wallet-for-woocommerce' ),
		);
		$views   = array();
		foreach ( $labels as $status => $label ) {
			$url              = '' === $status ? AdminPage::url( 'customers' ) : AdminPage::url( 'customers', array( 'status' => $status ) );
			$views[ $status ] = sprintf( '<a href="%1$s"%2$s>%3$s</a>', esc_url( $url ), $current === $status ? ' class="current" aria-current="page"' : '', esc_html( $label ) );
		}
		return $views;
	}

	/**
	 * Loads the items.
	 *
	 * @since 1.0.0
	 */
	public function prepare_items() {
		$per_page = $this->get_items_per_page( 'ollet_customers_per_page', 20 );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list parameters.
		$args = array(
			'search'   => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
			'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'currency' => $this->currencies->base()->code(),
			'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'updated',
			'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$result                = $this->accounts->paginate( $args, $per_page, $this->get_pagenum() );
		$this->items           = $result['items'];
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'customer' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Empty state.
	 *
	 * @since 1.0.0
	 */
	public function no_items() {
		esc_html_e( 'No wallets found. A wallet is created the first time a customer tops up, receives a refund or store credit, or opens the wallet page.', 'ollet-wallet-for-woocommerce' );
	}

	/**
	 * Customer column.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_customer( $item ) {
		$user_id = (int) $item['user_id'];
		$url     = AdminPage::customer_url( $user_id );

		if ( null === $item['user_login'] ) {
			/* translators: %d: user id. */
			$name = sprintf( __( 'Deleted user #%d', 'ollet-wallet-for-woocommerce' ), $user_id );
			return '<strong><a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a></strong>';
		}

		$name  = '' !== (string) $item['display_name'] ? (string) $item['display_name'] : (string) $item['user_login'];
		$html  = get_avatar( $user_id, 32, '', '', array( 'class' => 'ollet-avatar' ) );
		$html .= '<strong><a class="row-title" href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a></strong>';
		$html .= '<br><span class="ollet-muted">' . esc_html( (string) $item['user_email'] ) . '</span>';

		$actions = array(
			'view' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'View wallet', 'ollet-wallet-for-woocommerce' ) . '</a>',
		);
		if ( current_user_can( 'edit_user', $user_id ) ) {
			$actions['profile'] = '<a href="' . esc_url( get_edit_user_link( $user_id ) ) . '">' . esc_html__( 'Profile', 'ollet-wallet-for-woocommerce' ) . '</a>';
		}
		return $html . $this->row_actions( $actions );
	}

	/**
	 * Balance column.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_balance( $item ) {
		return '<strong>' . Format::minor( (int) $item['balance_minor'], (string) $item['currency'], $this->scale( (string) $item['currency'] ) ) . '</strong>';
	}

	/**
	 * Held column.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_held( $item ) {
		$held = (int) $item['held_minor'];
		return 0 === $held ? '<span class="ollet-muted">&ndash;</span>' : Format::minor( $held, (string) $item['currency'], $this->scale( (string) $item['currency'] ) );
	}

	/**
	 * Status column.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_status( $item ) {
		return Screens::status_badge( (string) $item['status'] );
	}

	/**
	 * Last activity column.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_updated( $item ) {
		return esc_html( Format::datetime( (string) $item['updated_at'] ) );
	}

	/**
	 * Currency scale.
	 *
	 * @param string $currency Currency code.
	 */
	private function scale( string $currency ): int {
		return $this->currencies->get( $currency )->scale();
	}
}
