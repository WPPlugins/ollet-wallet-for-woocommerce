<?php
/**
 * Personal data export, erasure and privacy policy text.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Privacy;

use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Money\Parser;
use OlletWalletForWooCommerce\Support\Database;
use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates with the WordPress privacy tools.
 *
 * Export: balances and every ledger entry of the person.
 * Erase: free-text notes (which may contain personal data) are removed; amounts, dates
 * and balances are kept because they are financial records the store must retain. This
 * is the only place where existing ledger rows are modified, and only their note columns.
 *
 * @since 1.0.0
 */
final class Privacy implements Hookable {

	const BATCH = 200;

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $accounts;

	/**
	 * Entry repository.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Database helper.
	 *
	 * @var Database
	 */
	private Database $db;

	/**
	 * Fund types.
	 *
	 * @var FundTypes
	 */
	private FundTypes $fund_types;

	/**
	 * Reasons.
	 *
	 * @var Reasons
	 */
	private Reasons $reasons;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param AccountService  $accounts   Account service.
	 * @param EntryRepository $entries    Entry repository.
	 * @param Database        $db         Database helper.
	 * @param FundTypes       $fund_types Fund types.
	 * @param Reasons         $reasons    Reasons.
	 */
	public function __construct( AccountService $accounts, EntryRepository $entries, Database $db, FundTypes $fund_types, Reasons $reasons ) {
		$this->accounts   = $accounts;
		$this->entries    = $entries;
		$this->db         = $db;
		$this->fund_types = $fund_types;
		$this->reasons    = $reasons;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	/**
	 * Registers the exporter.
	 *
	 * @since 1.0.0
	 * @param array<string, array<string, mixed>> $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporter( $exporters ) {
		$exporters['ollet-wallet'] = array(
			'exporter_friendly_name' => __( 'Store wallet', 'ollet-wallet-for-woocommerce' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @since 1.0.0
	 * @param array<string, array<string, mixed>> $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_eraser( $erasers ) {
		$erasers['ollet-wallet'] = array(
			'eraser_friendly_name' => __( 'Store wallet', 'ollet-wallet-for-woocommerce' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exports wallet data, one batch of ledger entries per page.
	 *
	 * @since 1.0.0
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data:array<int, array<string, mixed>>,done:bool}
	 */
	public function export( $email, $page = 1 ): array {
		$user    = get_user_by( 'email', (string) $email );
		$account = $user ? $this->accounts->get( (int) $user->ID ) : null;
		if ( ! $user || null === $account ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page  = max( 1, (int) $page );
		$data  = array();
		$scale = $this->accounts->summary( (int) $user->ID )['currency']->scale();

		if ( 1 === $page ) {
			$summary = $this->accounts->summary( (int) $user->ID );
			$fields  = array(
				array(
					'name'  => __( 'Status', 'ollet-wallet-for-woocommerce' ),
					'value' => $account->status,
				),
				array(
					'name'  => __( 'Currency', 'ollet-wallet-for-woocommerce' ),
					'value' => $account->currency,
				),
				array(
					'name'  => __( 'Balance', 'ollet-wallet-for-woocommerce' ),
					'value' => $summary['balance']->to_decimal(),
				),
			);
			foreach ( $summary['funds'] as $slug => $money ) {
				$fields[] = array(
					'name'  => $this->fund_types->label( $slug ),
					'value' => $money->to_decimal(),
				);
			}
			$data[] = array(
				'group_id'    => 'ollet-wallet',
				'group_label' => __( 'Store wallet', 'ollet-wallet-for-woocommerce' ),
				'item_id'     => 'ollet-wallet-' . $account->id,
				'data'        => $fields,
			);
		}

		$rows = $this->db->rows( $this->db->prepare( 'SELECT * FROM %i WHERE account_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', $this->db->table( 'ledger' ), $account->id, self::BATCH, ( $page - 1 ) * self::BATCH ) );
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'ollet-wallet-transactions',
				'group_label' => __( 'Store wallet transactions', 'ollet-wallet-for-woocommerce' ),
				'item_id'     => 'ollet-entry-' . (int) $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Date (UTC)', 'ollet-wallet-for-woocommerce' ),
						'value' => substr( (string) $row['created_at'], 0, 19 ),
					),
					array(
						'name'  => __( 'Type', 'ollet-wallet-for-woocommerce' ),
						'value' => $this->reasons->label( (string) $row['reason'] ),
					),
					array(
						'name'  => __( 'Amount', 'ollet-wallet-for-woocommerce' ),
						'value' => ( 'credit' === $row['direction'] ? '+' : '-' ) . Parser::format( (int) $row['amount_minor'], $scale ) . ' ' . $row['currency'],
					),
					array(
						'name'  => __( 'Fund type', 'ollet-wallet-for-woocommerce' ),
						'value' => $this->fund_types->label( (string) $row['fund_type'] ),
					),
					array(
						'name'  => __( 'Balance after', 'ollet-wallet-for-woocommerce' ),
						'value' => Parser::format( (int) $row['balance_after_minor'], $scale ),
					),
					array(
						'name'  => __( 'Note', 'ollet-wallet-for-woocommerce' ),
						'value' => (string) $row['note'],
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < self::BATCH,
		);
	}

	/**
	 * Removes free-text notes; keeps the financial record.
	 *
	 * @since 1.0.0
	 * @param string $email Email address.
	 * @param int    $page  Page (all notes are cleared in one statement).
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public function erase( $email, $page = 1 ): array {
		$user    = get_user_by( 'email', (string) $email );
		$account = $user ? $this->accounts->get( (int) $user->ID ) : null;
		if ( ! $user || null === $account ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		// Privacy erasure: only the note columns are cleared. Amounts and balances are never touched.
		$removed = $this->db->exec( $this->db->prepare( 'UPDATE %i SET note = NULL, internal_note = NULL WHERE account_id = %d AND ( note IS NOT NULL OR internal_note IS NOT NULL )', $this->db->table( 'ledger' ), $account->id ) );

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => true,
			'messages'       => array( __( 'Store wallet transactions (amounts, dates and balances) were kept because they are financial records. Their notes were removed.', 'ollet-wallet-for-woocommerce' ) ),
			'done'           => true,
		);
	}

	/**
	 * Suggests privacy policy text.
	 *
	 * @since 1.0.0
	 */
	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Ollet stores wallet records for customers with an account. Adjust this text to your store.', 'ollet-wallet-for-woocommerce' ) . '</p>'
			. '<h2>' . esc_html__( 'Store wallet', 'ollet-wallet-for-woocommerce' ) . '</h2>'
			. '<p>' . esc_html__( 'If you use your store wallet, we keep a record of your wallet balance and of every transaction (top-ups, payments, refunds and store credit) with its date, amount, the related order and any note. We need these records to provide the wallet and to meet our accounting obligations, so they are kept even if you ask us to delete your personal data; in that case we remove the notes and keep the amounts.', 'ollet-wallet-for-woocommerce' ) . '</p>'
			. '<p>' . esc_html__( 'Wallet data is stored on our website only and is not shared with third parties by the wallet. You can request an export of your wallet data at any time.', 'ollet-wallet-for-woocommerce' ) . '</p>';

		wp_add_privacy_policy_content( __( 'Ollet – Wallet for WooCommerce', 'ollet-wallet-for-woocommerce' ), wp_kses_post( $content ) );
	}
}
