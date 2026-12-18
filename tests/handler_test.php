<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace paygw_btcpay;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(\paygw_btcpay\webhook\handler::class)]
/**
 * Verify that only fully settled invoices grant access.
 *
 * @package paygw_btcpay
 * @copyright 2026 Libreria de Satoshi
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \paygw_btcpay\webhook\handler
 */
final class handler_test extends \advanced_testcase {
    /** @var \stdClass Transaction under test. */
    private $txn;
    /** @var \context_course Course context. */
    private $context;

    protected function setUp(): void {
        global $DB, $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->libdir . '/filelib.php');
        set_config('enabled', 1, 'paygw_btcpay');
        $generator = $this->getDataGenerator();
        $account = $generator->get_plugin_generator('core_payment')->create_payment_account();
        \core_payment\helper::save_payment_gateway((object) [
            'accountid' => $account->get('id'), 'gateway' => 'btcpay', 'enabled' => 1,
            'config' => json_encode([
                'btcpay_base_url' => 'https://btcpay.example.test', 'btcpay_store_id' => 'store',
                'btcpay_api_key' => 'test-key', 'btcpay_fulfill_status' => 'Settled',
            ]),
        ]);
        $course = $generator->create_course();
        $user = $generator->create_user();
        $this->context = \context_course::instance($course->id);
        $role = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        $itemid = enrol_get_plugin('fee')->add_instance($course, [
            'customint1' => $account->get('id'), 'cost' => 10, 'currency' => 'EUR', 'roleid' => $role->id,
        ]);
        $paymentid = \core_payment\helper::save_payment(
            $account->get('id'),
            'enrol_fee',
            'fee',
            $itemid,
            $user->id,
            10,
            'EUR',
            'btcpay'
        );
        $this->txn = (object) [
            'paymentid' => $paymentid, 'component' => 'enrol_fee', 'paymentarea' => 'fee',
            'itemid' => $itemid, 'userid' => $user->id, 'amount' => '10', 'currency' => 'EUR',
            'btcpay_invoice_id' => 'test-invoice', 'btcpay_checkout_url' => 'https://btcpay.example.test/i/test-invoice',
            'btcpay_status' => 'New', 'delivered' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ];
        $this->txn->id = $DB->insert_record('paygw_btcpay_txn', $this->txn);
    }

    /**
     * A confirmed partial payment must not enrol the student.
     */
    public function test_payment_settled_does_not_enrol(): void {
        \curl::mock_response(json_encode([
            'id' => 'test-invoice', 'status' => 'New', 'additionalStatus' => 'PaidPartial',
        ]));
        webhook\handler::process_webhook(['type' => 'InvoicePaymentSettled', 'invoiceId' => 'test-invoice'], 'test-invoice');
        $this->assert_access(false);
    }

    /**
     * Ignored events must not deliver using an old stored status.
     */
    public function test_unknown_event_does_not_use_stale_status(): void {
        global $DB;
        $DB->set_field('paygw_btcpay_txn', 'btcpay_status', 'Settled', ['id' => $this->txn->id]);
        webhook\handler::process_webhook(['type' => 'UnknownEvent'], 'test-invoice');
        $this->assert_access(false);
    }

    /**
     * Verify settlement against the invoice API.
     *
     * @dataProvider invoice_states
     * @param array $invoice Invoice API response
     * @param bool $deliver Expected access
     */
    #[DataProvider('invoice_states')]
    public function test_settlement_requires_verified_invoice(array $invoice, bool $deliver): void {
        global $DB;
        \curl::mock_response(json_encode($invoice));
        webhook\handler::process_webhook(['type' => 'InvoiceSettled', 'invoiceId' => 'test-invoice'], 'test-invoice');
        $this->assert_access($deliver);
        $this->assertSame(
            $deliver ? 'Settled' : 'Review',
            $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id])
        );
    }

    /**
     * Invoice API responses, including malformed and mismatched responses.
     */
    public static function invoice_states(): array {
        $invoice = ['id' => 'test-invoice', 'status' => 'Settled', 'additionalStatus' => 'None',
            'amount' => '10', 'currency' => 'EUR'];
        return [
            'full payment' => [$invoice, true],
            'overpayment' => [array_replace($invoice, ['additionalStatus' => 'PaidOver']), true],
            'partial payment' => [array_replace($invoice, ['status' => 'New', 'additionalStatus' => 'PaidPartial']), false],
            'manually settled partial' => [array_replace($invoice, ['additionalStatus' => 'PaidPartial']), false],
            'late payment' => [array_replace($invoice, ['additionalStatus' => 'PaidLate']), false],
            'unconfirmed' => [array_replace($invoice, ['status' => 'Processing']), false],
            'expired' => [array_replace($invoice, ['status' => 'Expired']), false],
            'unknown additional status' => [array_replace($invoice, ['additionalStatus' => 'Other']), false],
            'missing additional status' => [array_diff_key($invoice, ['additionalStatus' => true]), false],
            'same amount with decimals' => [array_replace($invoice, ['amount' => '10.00']), true],
            'lower amount' => [array_replace($invoice, ['amount' => '0.01']), false],
            'lower amount overpaid' => [array_replace($invoice, ['amount' => '0.01', 'additionalStatus' => 'PaidOver']), false],
            'other currency' => [array_replace($invoice, ['currency' => 'ARS']), false],
            'missing amount' => [array_diff_key($invoice, ['amount' => true]), false],
            'missing currency' => [array_diff_key($invoice, ['currency' => true]), false],
        ];
    }

    /**
     * An API decoding failure must leave delivery retryable.
     */
    public function test_verification_failure_does_not_enrol_and_can_retry(): void {
        \curl::mock_response('not-json');
        try {
            webhook\handler::process_webhook(['type' => 'InvoiceSettled'], 'test-invoice');
            $this->fail('Invoice verification failure must propagate for webhook redelivery.');
        } catch (\moodle_exception $e) {
            $this->assert_access(false);
        }
        \curl::mock_response(json_encode(['id' => 'test-invoice', 'status' => 'Settled', 'additionalStatus' => 'None',
            'amount' => '10', 'currency' => 'EUR']));
        webhook\handler::process_webhook(['type' => 'InvoiceSettled'], 'test-invoice');
        $this->assert_access(true);
    }

    /**
     * Arbitrary payload status must not override a payment-level event.
     */
    public function test_payment_event_cannot_override_status(): void {
        \curl::mock_response(json_encode([
            'id' => 'test-invoice', 'status' => 'New', 'additionalStatus' => 'PaidPartial',
        ]));
        webhook\handler::process_webhook([
            'type' => 'InvoicePaymentSettled', 'status' => 'Settled', 'data' => ['status' => 'Settled'],
        ], 'test-invoice');
        $this->assert_access(false);
    }

    /**
     * Existing early-delivery configuration must not bypass settlement verification.
     */
    public function test_legacy_processing_configuration_does_not_enrol(): void {
        global $DB;
        $gateway = $DB->get_record('payment_gateways', ['gateway' => 'btcpay'], '*', MUST_EXIST);
        $config = json_decode($gateway->config, true);
        $config['btcpay_fulfill_status'] = 'Processing';
        $gateway->config = json_encode($config);
        $DB->update_record('payment_gateways', $gateway);
        webhook\handler::process_webhook(['type' => 'InvoiceProcessing'], 'test-invoice');
        $this->assert_access(false);
    }

    /**
     * A response belonging to another invoice must never grant access.
     */
    public function test_mismatched_invoice_is_rejected(): void {
        \curl::mock_response(json_encode(['id' => 'other-invoice', 'status' => 'Settled', 'additionalStatus' => 'None',
            'amount' => '10', 'currency' => 'EUR']));
        try {
            webhook\handler::process_webhook(['type' => 'InvoiceSettled'], 'test-invoice');
            $this->fail('The fetched invoice must match the saved invoice ID.');
        } catch (\moodle_exception $e) {
            $this->assert_access(false);
        }
    }

    /**
     * Repeated valid delivery must keep one enrolment.
     */
    public function test_duplicate_settlement_is_idempotent(): void {
        global $DB;
        \curl::mock_response(json_encode(['id' => 'test-invoice', 'status' => 'Settled', 'additionalStatus' => 'None',
            'amount' => '10', 'currency' => 'EUR']));
        webhook\handler::process_webhook(['type' => 'InvoiceSettled'], 'test-invoice');
        webhook\handler::process_webhook(['type' => 'InvoiceSettled'], 'test-invoice');
        $this->assert_access(true);
        $this->assertEquals(1, $DB->count_records('user_enrolments', ['userid' => $this->txn->userid]));
    }

    /**
     * Delayed lifecycle events must not erase a settlement review decision.
     *
     * @dataProvider lifecycle_events
     * @param string $type Delayed event type
     */
    #[DataProvider('lifecycle_events')]
    public function test_delayed_event_preserves_review(string $type): void {
        global $DB;
        \curl::mock_response(json_encode([
            'id' => 'test-invoice', 'status' => 'Expired', 'additionalStatus' => 'PaidLate',
        ]));
        webhook\handler::process_webhook(['type' => 'InvoicePaidAfterExpiration'], 'test-invoice');
        $this->assertSame('Review', $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id]));

        webhook\handler::process_webhook(['type' => $type], 'test-invoice');
        $this->assertSame('Review', $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id]));
        $this->assert_access(false);
    }

    /**
     * Lifecycle callbacks that may be redelivered after a settlement decision.
     */
    public static function lifecycle_events(): array {
        return [
            'created' => ['InvoiceCreated'],
            'processing' => ['InvoiceProcessing'],
            'expired' => ['InvoiceExpired'],
            'invalid' => ['InvoiceInvalid'],
        ];
    }

    /**
     * A review decision must still allow delivery after fresh settlement verification.
     */
    public function test_review_can_complete_after_verified_settlement(): void {
        global $DB;
        \curl::mock_response(json_encode([
            'id' => 'test-invoice', 'status' => 'New', 'additionalStatus' => 'PaidPartial',
        ]));
        webhook\handler::process_webhook(['type' => 'InvoicePaymentSettled'], 'test-invoice');
        $this->assertSame('Review', $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id]));
        $this->assert_access(false);

        \curl::mock_response(json_encode(['id' => 'test-invoice', 'status' => 'Settled', 'additionalStatus' => 'None',
            'amount' => '10', 'currency' => 'EUR']));
        webhook\handler::process_webhook(['type' => 'InvoiceSettled'], 'test-invoice');
        $this->assertSame('Settled', $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id]));
        $this->assert_access(true);
    }

    /**
     * Real payment and expiry events must flag partial and late payments for review.
     *
     * @dataProvider payment_exceptions
     * @param string $type Webhook event
     * @param string $status Current invoice status
     * @param string $additionalstatus Current payment exception
     */
    #[DataProvider('payment_exceptions')]
    public function test_payment_exception_requires_review(string $type, string $status, string $additionalstatus): void {
        global $DB;
        \curl::mock_response(json_encode([
            'id' => 'test-invoice', 'status' => $status, 'additionalStatus' => $additionalstatus,
        ]));
        webhook\handler::process_webhook(['type' => $type], 'test-invoice');
        $this->assertSame('Review', $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id]));
        $this->assert_access(false);
    }

    /**
     * Events and invoice states observed for partial and late payments.
     */
    public static function payment_exceptions(): array {
        return [
            'partial received' => ['InvoiceReceivedPayment', 'New', 'PaidPartial'],
            'partial confirmed' => ['InvoicePaymentSettled', 'New', 'PaidPartial'],
            'partial expired' => ['InvoiceExpiredPaidPartial', 'Expired', 'PaidPartial'],
            'late received' => ['InvoiceReceivedPayment', 'Expired', 'PaidLate'],
            'late confirmed' => ['InvoicePaymentSettled', 'Expired', 'PaidLate'],
            'paid after expiry' => ['InvoicePaidAfterExpiration', 'Expired', 'PaidLate'],
        ];
    }

    /**
     * Review-only events must not deliver even when the API reports an eligible invoice.
     *
     * @dataProvider review_events
     * @param string $type Webhook event
     */
    #[DataProvider('review_events')]
    public function test_review_event_cannot_deliver_settled_invoice(string $type): void {
        global $DB;
        $DB->set_field('paygw_btcpay_txn', 'btcpay_status', 'Review', ['id' => $this->txn->id]);
        \curl::mock_response(json_encode(['id' => 'test-invoice', 'status' => 'Settled', 'additionalStatus' => 'None',
            'amount' => '10', 'currency' => 'EUR']));
        webhook\handler::process_webhook(['type' => $type, 'status' => 'Settled'], 'test-invoice');
        $this->assertSame('Review', $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id]));
        $this->assert_access(false);
    }

    /**
     * Events which inspect invoices for review but never authorize delivery.
     */
    public static function review_events(): array {
        return [
            'received' => ['InvoiceReceivedPayment'],
            'confirmed' => ['InvoicePaymentSettled'],
            'late' => ['InvoicePaidAfterExpiration'],
            'partial expired' => ['InvoiceExpiredPaidPartial'],
        ];
    }

    /**
     * A failed review lookup must propagate for retry, then classify without delivery.
     */
    public function test_review_lookup_failure_can_retry(): void {
        global $DB;
        \curl::mock_response('not-json');
        try {
            webhook\handler::process_webhook(['type' => 'InvoiceReceivedPayment'], 'test-invoice');
            $this->fail('A failed review lookup must propagate for webhook redelivery.');
        } catch (\moodle_exception $e) {
            $this->assert_access(false);
        }
        \curl::mock_response(json_encode([
            'id' => 'test-invoice', 'status' => 'New', 'additionalStatus' => 'PaidPartial',
        ]));
        webhook\handler::process_webhook(['type' => 'InvoiceReceivedPayment'], 'test-invoice');
        $this->assertSame('Review', $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id]));
        $this->assert_access(false);
    }

    /**
     * A payment without an amount must never be delivered, even if the invoice matches it.
     */
    public function test_zero_amount_does_not_enrol(): void {
        global $DB;
        $DB->set_field('paygw_btcpay_txn', 'amount', '0', ['id' => $this->txn->id]);
        \curl::mock_response(json_encode(['id' => 'test-invoice', 'status' => 'Settled', 'additionalStatus' => 'None',
            'amount' => '0', 'currency' => 'EUR']));
        webhook\handler::process_webhook(['type' => 'InvoiceSettled'], 'test-invoice');
        $this->assertSame('Review', $DB->get_field('paygw_btcpay_txn', 'btcpay_status', ['id' => $this->txn->id]));
        $this->assert_access(false);
    }

    /**
     * A payment whose amount is zero must not be created.
     */
    public function test_zero_amount_is_not_created(): void {
        global $DB;
        $count = $DB->count_records('payments');
        external\create_payment::execute('enrol_fee', 'fee', $this->txn->itemid);
        $this->assertSame($count + 1, $DB->count_records('payments'));
        $DB->set_field('enrol', 'cost', '0', ['id' => $this->txn->itemid]);
        try {
            external\create_payment::execute('enrol_fee', 'fee', $this->txn->itemid);
            $this->fail('A zero amount must be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_invalid_amount', $e->errorcode);
            $this->assertSame($count + 1, $DB->count_records('payments'));
        }
    }

    /**
     * Every configured secret must be collected once, ignoring gateways without a secret and other gateways.
     */
    public function test_webhook_secrets(): void {
        $this->assertSame([], webhook\handler::get_webhook_secrets());
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        foreach ([['btcpay', 1, 'one'], ['btcpay', 0, 'two'], ['btcpay', 1, 'one'], ['paypal', 1, 'three']] as $gateway) {
            \core_payment\helper::save_payment_gateway((object) [
                'accountid' => $generator->create_payment_account()->get('id'), 'gateway' => $gateway[0], 'enabled' => $gateway[1],
                'config' => json_encode(['btcpay_webhook_secret' => $gateway[2]]),
            ]);
        }
        $this->assertEqualsCanonicalizing(['one', 'two'], webhook\handler::get_webhook_secrets());
    }

    /**
     * Check the actual course entitlement and delivery record.
     *
     * @param bool $expected Whether access must have been granted
     */
    private function assert_access(bool $expected): void {
        global $DB;
        $this->assertSame($expected, is_enrolled($this->context, $this->txn->userid));
        $this->assertEquals((int) $expected, $DB->get_field('paygw_btcpay_txn', 'delivered', ['id' => $this->txn->id]));
    }
}
