<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Sutor_Lead_OS_Leads_Page {
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'sutor-lead-os-leads' ) ) { return; }
		wp_enqueue_style( 'sutor-lead-os-admin', SUTOR_LEAD_OS_URL . 'admin/css/admin.css', array(), SUTOR_LEAD_OS_VERSION );
	}

	public static function menu() {
		add_submenu_page(
			'sutor-lead-os',
			'Leads',
			'Leads',
			'manage_options',
			'sutor-lead-os-leads',
			array( __CLASS__, 'render' )
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$page = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 );
		$per  = 50;
		$total = Sutor_Lead_OS_DB::count_leads();
		$leads = Sutor_Lead_OS_DB::list_leads( $per, ( $page - 1 ) * $per );
		$questions = Sutor_Lead_OS_Settings::get();
		$questions = ( isset( $questions['questions'] ) && is_array( $questions['questions'] ) ) ? $questions['questions'] : array();
		?>
		<div class="wrap slos-admin slos-leads">
			<h1>Lead OS — Leads</h1>
			<p><?php echo esc_html( $total ); ?> total leads stored in the WordPress database.</p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th class="slos-col-created">Created (UTC)</th>
						<th class="slos-col-lead-id">Lead ID</th>
						<th class="slos-col-name">Name</th>
						<th class="slos-col-phone">Phone</th>
						<th class="slos-col-qualified">Qualified</th>
						<th class="slos-col-reason">Reason</th>
						<th class="slos-col-attribution">Attribution</th>
						<th class="slos-col-answers">Answers</th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $leads ) ) : ?>
					<tr><td colspan="8">No leads yet.</td></tr>
				<?php else : foreach ( $leads as $lead ) : ?>
					<tr>
						<td class="slos-col-created"><?php echo esc_html( $lead->created_at ); ?></td>
						<td class="slos-col-lead-id"><code><?php echo esc_html( $lead->lead_id ); ?></code></td>
						<td class="slos-col-name"><?php echo esc_html( $lead->contact_name ); ?></td>
						<td class="slos-col-phone"><?php echo esc_html( $lead->contact_phone ); ?></td>
						<td class="slos-col-qualified"><?php echo (int) $lead->qualified ? 'Yes' : 'No'; ?></td>
						<td class="slos-col-reason"><?php echo esc_html( $lead->qualify_reason ); ?></td>
						<td class="slos-col-attribution">
							<?php
							$bits = array_filter( array(
								$lead->gclid ? 'gclid' : '',
								$lead->utm_source ? 'utm:' . $lead->utm_source : '',
							) );
							echo esc_html( implode( ', ', $bits ) );
							?>
							<div class="description slos-landing" title="<?php echo esc_attr( $lead->landing_page ); ?>"><?php echo esc_html( $lead->landing_page ); ?></div>
						</td>
						<td class="slos-col-answers"><?php echo self::answers_html( $lead, $questions ); ?></td>
					</tr>
				<?php endforeach; endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Readable Answers cell. Uses the same option-id mapping as the WhatsApp message.
	 *
	 * @param object $lead
	 * @param array  $questions Settings questions, in display order.
	 * @return string
	 */
	public static function answers_html( $lead, $questions ) {
		$raw = isset( $lead->answers ) ? (string) $lead->answers : '';
		$trimmed = trim( $raw );
		$decoded = json_decode( $trimmed, true );
		if ( '' === $trimmed || JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) || '{' !== substr( $trimmed, 0, 1 ) ) {
			return '<code class="slos-answers-raw">' . esc_html( $raw ) . '</code>';
		}

		$name_ids  = array();
		$phone_ids = array();
		$first_text = '';
		$explicit_name = false;
		foreach ( $questions as $q ) {
			if ( ! is_array( $q ) || ! isset( $q['id'] ) ) { continue; }
			$id    = (string) $q['id'];
			$type  = isset( $q['type'] ) ? (string) $q['type'] : '';
			$label = isset( $q['label'] ) ? (string) $q['label'] : '';
			if ( 'phone' === $type || 'phone' === $id ) {
				$phone_ids[] = $id;
			}
			$looks_name = ( 'name' === $id ) || ( 'text' === $type && ( false !== stripos( $label, 'name' ) || false !== strpos( $label, '名' ) || false !== strpos( $label, '稱呼' ) ) );
			if ( $looks_name ) {
				$name_ids[] = $id;
				$explicit_name = true;
			}
			if ( '' === $first_text && 'text' === $type && array_key_exists( $id, $decoded ) ) {
				$first_text = $id;
			}
		}
		if ( ! $explicit_name && '' !== $first_text ) {
			$name_ids[] = $first_text;
		}

		$rows  = array();
		$seen  = array();
		$contact_name  = isset( $lead->contact_name ) ? (string) $lead->contact_name : '';
		$contact_phone = isset( $lead->contact_phone ) ? (string) $lead->contact_phone : '';

		foreach ( $questions as $q ) {
			if ( ! is_array( $q ) || ! isset( $q['id'] ) ) { continue; }
			$id = (string) $q['id'];
			if ( ! array_key_exists( $id, $decoded ) ) { continue; }
			$seen[ $id ] = true;
			$display = Sutor_Lead_OS_Rest::format_answer_label( $q, $decoded[ $id ] );
			if ( self::hides_contact_duplicate( $id, $display, $name_ids, $phone_ids, $contact_name, $contact_phone ) ) {
				continue;
			}
			$q_label = ( isset( $q['label'] ) && '' !== trim( (string) $q['label'] ) ) ? (string) $q['label'] : $id;
			$rows[] = array( $q_label, $display );
		}

		foreach ( $decoded as $id => $val ) {
			$id = (string) $id;
			if ( isset( $seen[ $id ] ) ) { continue; }
			$display = self::format_unknown_answer( $val );
			if ( self::hides_contact_duplicate( $id, $display, array( 'name' ), array( 'phone' ), $contact_name, $contact_phone ) ) {
				continue;
			}
			$rows[] = array( $id, $display );
		}

		if ( empty( $rows ) ) {
			return '<span class="description">—</span>';
		}

		$html = '<dl class="slos-answers">';
		foreach ( $rows as $row ) {
			$html .= '<div class="slos-answer"><dt>' . esc_html( $row[0] ) . '</dt><dd>' . esc_html( $row[1] ) . '</dd></div>';
		}
		$html .= '</dl>';
		return $html;
	}

	/**
	 * @param string $id
	 * @param string $display
	 * @param array  $name_ids
	 * @param array  $phone_ids
	 * @param string $contact_name
	 * @param string $contact_phone
	 * @return bool
	 */
	private static function hides_contact_duplicate( $id, $display, $name_ids, $phone_ids, $contact_name, $contact_phone ) {
		$value = trim( (string) $display );
		if ( in_array( $id, $phone_ids, true ) && '' !== $contact_phone && $value === trim( $contact_phone ) ) {
			return true;
		}
		if ( in_array( $id, $name_ids, true ) && '' !== $contact_name && $value === trim( $contact_name ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Answer whose question is no longer in settings. Option ids stay raw.
	 *
	 * @param mixed $val
	 * @return string
	 */
	private static function format_unknown_answer( $val ) {
		if ( is_array( $val ) ) {
			$parts = array();
			foreach ( $val as $item ) {
				$parts[] = is_scalar( $item ) ? (string) $item : wp_json_encode( $item );
			}
			return implode( ', ', $parts );
		}
		if ( is_scalar( $val ) || null === $val ) {
			return (string) $val;
		}
		$encoded = wp_json_encode( $val );
		return is_string( $encoded ) ? $encoded : '';
	}
}
