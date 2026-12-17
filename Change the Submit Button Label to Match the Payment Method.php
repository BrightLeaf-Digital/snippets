<?php
/**
 * Change the Submit Button Label to Match the Payment Method
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show "Pay with Card", "Pay with PayPal" or any other label on the submit button, depending on
 * which payment feed will process the order, and switch it as the visitor changes their choices.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - A payment add-on with feeds on the form: Stripe, PayPal Checkout, Square, or any other
 *   payment add-on built on the Gravity Forms add-on framework.
 *
 * CONFIGURATION:
 * - `BLD_PAYBUTTON_LABELS`: the payment add-on's slug mapped to the button label, for example
 *   `[ 'gravityformsstripe' => 'Pay with Card', 'gravityformsppcp' => 'Pay with PayPal' ]`.
 *   Common slugs: `gravityformsstripe` (Stripe), `gravityformsppcp` (PayPal Checkout),
 *   `gravityformssquare` (Square), `gravityformspaypal` (PayPal Standard).
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Give each payment feed a condition, for example "Payment method is Card" on the Stripe
 *   feed and "Payment method is PayPal" on the PayPal feed, and list both add-ons in the config.
 * - The button shows the label of the first feed whose condition matches the form as filled in.
 *   When no listed feed matches, it shows the form's own button text.
 *
 * FEATURES:
 * - Reads the same feed conditions the payment add-ons use, with the Gravity Forms rule engine,
 *   so the label always names the feed that will run.
 * - Feeds are checked in the order of the config, then in each add-on's feed order.
 * - Works on multi-page forms and after an AJAX validation error re-renders the form.
 * - Only changes the button text. Which feed runs is still decided on the server.
 *
 * NOTES:
 * - Inactive feeds are ignored. A feed without a condition always matches, so list it last.
 * - Feed rules on the payment status are left out: no payment has a status before submission.
 * - Image submit buttons are left alone.
 * - Crowded payment fields are not feeds, so Crowded is not a slug here. Crowded's own field
 *   setting already hides the button for ACH and wallet payments; this snippet only changes the
 *   text, so the two can run on the same form.
 */

// === BEGIN CONFIG ===
/**
 * Button labels per payment add-on.
 *
 * @config array Payment add-on slug mapped to the button label
 */
const BLD_PAYBUTTON_LABELS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFFormDisplay' ) ) {
			return;
		}
		add_filter( 'gform_has_conditional_logic', 'bld_paybutton_needs_logic', 10, 2 );
		add_action( 'gform_register_init_scripts', 'bld_paybutton_script', 10, 1 );
	}
);

/**
 * The mapped payment feeds of a form, in the order they are checked: label and condition.
 *
 * @param mixed $form Form.
 * @return array[] Each [ 'label' => string, 'logic' => array|null ].
 */
function bld_paybutton_feeds( $form ) {
	static $cache = [];
	$form_id = is_array( $form ) ? absint( rgar( $form, 'id' ) ) : 0;
	if ( ! $form_id ) {
		return [];
	}
	if ( isset( $cache[ $form_id ] ) ) {
		return $cache[ $form_id ];
	}
	$out = [];
	foreach ( (array) BLD_PAYBUTTON_LABELS as $slug => $label ) {
		$slug  = sanitize_key( (string) $slug );
		$label = trim( wp_strip_all_tags( (string) $label ) );
		if ( '' === $slug || '' === $label ) {
			continue;
		}
		$feeds = GFAPI::get_feeds( null, $form_id, $slug, true );
		if ( is_wp_error( $feeds ) || ! is_array( $feeds ) ) {
			continue;
		}
		// The add-ons check their feeds in feed order, then by ID.
		usort(
			$feeds,
			static function ( $a, $b ) {
				return [ (int) rgar( $a, 'feed_order' ), (int) rgar( $a, 'id' ) ] <=> [ (int) rgar( $b, 'feed_order' ), (int) rgar( $b, 'id' ) ];
			}
		);
		foreach ( $feeds as $feed ) {
			$out[] = [ 'label' => $label, 'logic' => bld_paybutton_logic( rgar( $feed, 'meta' ) ) ];
		}
	}
	$cache[ $form_id ] = $out;
	return $out;
}

/**
 * A feed's condition as the browser rule engine reads it, or null when it always runs.
 *
 * @param mixed $meta Feed meta.
 * @return array|null
 */
function bld_paybutton_logic( $meta ) {
	if ( ! is_array( $meta ) || ! rgar( $meta, 'feed_condition_conditional_logic' ) ) {
		return null;
	}
	$logic = rgars( $meta, 'feed_condition_conditional_logic_object/conditionalLogic' );
	if ( ! is_array( $logic ) || empty( $logic['rules'] ) || ! is_array( $logic['rules'] ) ) {
		return null;
	}
	$rules = [];
	foreach ( $logic['rules'] as $rule ) {
		// No payment has a status before the form is sent.
		if ( is_array( $rule ) && 'payment_status' !== rgar( $rule, 'fieldId' ) ) {
			$rules[] = [
				'fieldId'  => (string) rgar( $rule, 'fieldId' ),
				'operator' => (string) rgar( $rule, 'operator' ),
				'value'    => (string) rgar( $rule, 'value' ),
			];
		}
	}
	if ( ! $rules ) {
		return null;
	}
	return [
		'actionType' => 'hide' === rgar( $logic, 'actionType' ) ? 'hide' : 'show',
		'logicType'  => 'any' === rgar( $logic, 'logicType' ) ? 'any' : 'all',
		'rules'      => $rules,
	];
}

/**
 * Loads the Gravity Forms rule engine on forms whose mapped feeds have conditions.
 *
 * @param bool  $has  Whether the form has conditional logic (filter value).
 * @param mixed $form Form.
 * @return bool
 */
function bld_paybutton_needs_logic( $has, $form ) {
	if ( $has ) {
		return $has;
	}
	foreach ( bld_paybutton_feeds( $form ) as $feed ) {
		if ( null !== $feed['logic'] ) {
			return true;
		}
	}
	return $has;
}

/**
 * Adds the label switcher to the form.
 *
 * @param mixed $form Form.
 * @return void
 */
function bld_paybutton_script( $form ) {
	$feeds = bld_paybutton_feeds( $form );
	if ( ! $feeds ) {
		return;
	}
	$config = wp_json_encode( [ 'form' => (int) $form['id'], 'feeds' => $feeds ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	$script = '(function(){const cfg=' . $config . ';' . <<<'JS'
const form = document.getElementById('gform_' + cfg.form);
const button = document.getElementById('gform_submit_button_' + cfg.form);
if (!form || !button || button.type === 'image') { return; }
const isInput = button.tagName === 'INPUT';
if (button.dataset.bldPaybuttonDefault === undefined) {
	button.dataset.bldPaybuttonDefault = isInput ? button.value : button.textContent;
}
const matches = (logic) => {
	if (!logic) { return true; }
	// The add-ons run a feed when its condition says "show".
	return typeof window.gf_get_field_action === 'function' && window.gf_get_field_action(cfg.form, logic) === 'show';
};
const apply = () => {
	const feed = cfg.feeds.find((f) => matches(f.logic));
	const label = feed ? feed.label : button.dataset.bldPaybuttonDefault;
	if (isInput) {
		if (button.value !== label) { button.value = label; }
	} else if (button.textContent !== label) {
		button.textContent = label;
	}
};
if (!form.dataset.bldPaybutton) {
	form.dataset.bldPaybutton = '1';
	form.addEventListener('change', apply);
	form.addEventListener('input', apply);
}
apply();
})();
JS;
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_paybutton', GFFormDisplay::ON_PAGE_RENDER, $script );
}
