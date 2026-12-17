<?php
/* Copyright (C) 2026		Pierre Grasswill		<da.grumpf@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    einvoicing/class/utils/EReporting.class.php
 * \ingroup einvoicing
 * \brief   Collect and send the e-reporting data: the sales that are not e-invoiced, and their cash-ins.
 *
 * Aggregated path: the module builds the flux 10 of each period and deposits it (EReportingFlux10).
 * Unitary path (SuperPDP): the module sends each operation, the platform aggregates them per period.
 */

dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/class/utils/EReportingFlux10.class.php');
dol_include_once('einvoicing/lib/einvoicing.lib.php');
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';


/**
 * E-reporting of the sales to private individuals (B2C) and of their cash-ins.
 */
class EInvoicingEReporting
{
	/** Goods subject to VAT (rule G1.68) */
	const CATEGORY_GOODS = 'TLB1';
	/** Services subject to VAT (rule G1.68) */
	const CATEGORY_SERVICES = 'TPS1';
	/** Goods and services not subject to VAT in France, distance sales included (rule G1.68) */
	const CATEGORY_NOT_TAXABLE_FR = 'TNT1';

	/** Name of the property holding the platform ids of the transactions sent for an invoice */
	const PROP_TRANSACTIONS = 'ereporting_b2c_transactions';
	/** Name of the property holding the platform id of the payment sent for a Dolibarr payment */
	const PROP_PAYMENT = 'ereporting_b2c_payment';

	/**
	 * @var DoliDB
	 */
	public $db;

	/**
	 * @var string[]
	 */
	public $errors = array();


	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Read the VAT regime of the company from the core setup, in the values the platforms use.
	 *
	 * Franchise en base when the company does not use VAT, else the periodicity of the VAT return
	 * (Tax/VAT setup): monthly and quarterly are the réel normal, annual is the régime simplifié.
	 *
	 * @return array{regime:string,ondebits:bool}	regime empty when the core setup does not say it
	 */
	public static function getVatRegimeFromSetup()
	{
		global $mysoc;

		$regime = '';
		if (empty($mysoc->tva_assuj)) {
			$regime = 'vat_exemption';
		} else {
			$periodicities = array(1 => 'monthly', 2 => 'quarterly', 3 => 'simplified');
			$regime = $periodicities[getDolGlobalInt('MAIN_INFO_VAT_RETURN')] ?? '';
		}

		return array('regime' => $regime, 'ondebits' => einvoicingVatOnDebits());
	}

	/**
	 * Tell whether an invoice that is not e-invoiced is reported as a B2C sale.
	 *
	 * A sale to a foreign company is the B2B international e-reporting, which has its own format.
	 *
	 * @param Facture	$invoice	Customer invoice, its thirdparty loaded
	 * @return bool
	 */
	public static function isB2C($invoice)
	{
		return !($invoice->thirdparty->isACompany() && $invoice->thirdparty->country_code !== 'FR');
	}

	/**
	 * List the validated customer invoices of a period that are out of the e-invoicing scope (e-reporting).
	 *
	 * @param int	$dateStart	First day of the period (timestamp)
	 * @param int	$dateEnd	Last day of the period (timestamp)
	 * @return int[]|false		Invoice ids, by date, false on error
	 */
	public function fetchReportableInvoiceIds($dateStart, $dateEnd)
	{
		$sql = "SELECT DISTINCT f.rowid, f.datef FROM " . $this->db->prefix() . "facture as f";
		$sql .= " INNER JOIN " . $this->db->prefix() . "einvoicing_extlinks as el ON el.element_id = f.rowid AND el.element_type = 'facture'";
		$sql .= " WHERE f.entity IN (" . getEntity('invoice') . ")";
		$sql .= " AND f.fk_statut > " . Facture::STATUS_DRAFT;
		$sql .= " AND f.datef >= '" . $this->db->idate($dateStart) . "'";
		$sql .= " AND f.datef <= '" . $this->db->idate($dateEnd) . "'";
		$sql .= " AND el.syncstatus = " . EInvoicing::STATUS_IGNORE;
		$sql .= " ORDER BY f.datef ASC, f.rowid ASC";

		return $this->fetchIds($sql);
	}

	/**
	 * List the invoices out of the e-invoicing scope that got a payment in a period, whatever their own date.
	 *
	 * @param int	$dateStart	First day of the period (timestamp)
	 * @param int	$dateEnd	Last day of the period (timestamp)
	 * @return int[]|false		Invoice ids, false on error
	 */
	public function fetchReportableInvoiceIdsPaidIn($dateStart, $dateEnd)
	{
		$sql = "SELECT DISTINCT f.rowid, f.datef FROM " . $this->db->prefix() . "facture as f";
		$sql .= " INNER JOIN " . $this->db->prefix() . "einvoicing_extlinks as el ON el.element_id = f.rowid AND el.element_type = 'facture'";
		$sql .= " INNER JOIN " . $this->db->prefix() . "paiement_facture as pf ON pf.fk_facture = f.rowid";
		$sql .= " INNER JOIN " . $this->db->prefix() . "paiement as p ON p.rowid = pf.fk_paiement";
		$sql .= " WHERE f.entity IN (" . getEntity('invoice') . ")";
		$sql .= " AND f.fk_statut > " . Facture::STATUS_DRAFT;
		$sql .= " AND p.datep >= '" . $this->db->idate($dateStart) . "'";
		$sql .= " AND p.datep <= '" . $this->db->idate($dateEnd) . "'";
		$sql .= " AND el.syncstatus = " . EInvoicing::STATUS_IGNORE;
		$sql .= " ORDER BY f.datef ASC, f.rowid ASC";

		return $this->fetchIds($sql);
	}

	/**
	 * Run a query whose first column is an invoice id.
	 *
	 * @param string	$sql	Query
	 * @return int[]|false		Ids, false on error
	 */
	private function fetchIds($sql)
	{
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->errors[] = $this->db->lasterror();
			return false;
		}
		$ids = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$ids[] = (int) $obj->rowid;
		}
		$this->db->free($resql);

		return $ids;
	}

	/**
	 * Category of an invoice line (rule G1.68), empty for a line that is not an operation (title, subtotal).
	 *
	 * @param FactureLigne	$line		Invoice line
	 * @param string		$country	Country code of the buyer
	 * @return string
	 */
	public static function lineCategory($line, $country)
	{
		if (!in_array((int) $line->product_type, array(0, 1), true)) {
			return '';
		}
		// No French VAT on a sale delivered or rendered abroad: not subject to VAT in France
		if ($country !== 'FR' && empty((float) $line->tva_tx)) {
			return self::CATEGORY_NOT_TAXABLE_FR;
		}

		return ((int) $line->product_type === 1) ? self::CATEGORY_SERVICES : self::CATEGORY_GOODS;
	}

	/**
	 * Build the B2C transactions of an invoice: one per category, its amounts split by VAT rate.
	 *
	 * Amounts are in the company currency, the one the VAT is declared in; a credit note gives negative ones.
	 *
	 * @param Facture	$invoice	Customer invoice, its lines and thirdparty loaded
	 * @return array<string,array<string,mixed>>	Transactions by category
	 */
	public static function buildB2CTransactions($invoice)
	{
		global $conf;

		$country = (string) $invoice->thirdparty->country_code;
		$byCategory = array();
		foreach ($invoice->lines as $line) {
			$category = self::lineCategory($line, $country);
			if ($category === '') {
				continue;
			}
			$rate = (string) price2num($line->tva_tx, 'MU');
			if (!isset($byCategory[$category][$rate])) {
				$byCategory[$category][$rate] = array('ht' => 0.0, 'tva' => 0.0);
			}
			$byCategory[$category][$rate]['ht'] += (float) $line->total_ht;
			$byCategory[$category][$rate]['tva'] += (float) $line->total_tva;
		}

		$date = dol_print_date($invoice->date, '%Y-%m-%d', 'tzserver');
		$isDeposit = ($invoice->type == Facture::TYPE_DEPOSIT);
		$transactions = array();
		foreach ($byCategory as $category => $rates) {
			$subtotals = array();
			$totalHt = 0.0;
			$totalTva = 0.0;
			foreach ($rates as $rate => $amounts) {
				$subtotals[] = array(
					'tax_percent' => self::decimal((float) $rate, 'MU'),
					'taxable_amount' => self::decimal($amounts['ht']),
					'tax_total' => self::decimal($amounts['tva']),
				);
				$totalHt += $amounts['ht'];
				$totalTva += $amounts['tva'];
			}
			$transaction = array(
				'date' => $date,
				'currency' => $conf->currency,
				'category_code' => $category,
				'tax_exclusive_amount' => self::decimal($totalHt),
				'tax_total' => self::decimal($totalTva),
				'tax_subtotals' => $subtotals,
				'role_code' => 'SE',
			);
			// Rule G1.67: the VAT option, the same code the e-invoice would carry (BT-8)
			$dueDateCode = einvoicingVatPointDateCode($category === self::CATEGORY_GOODS, $category === self::CATEGORY_SERVICES, $isDeposit);
			if ($dueDateCode !== '') {
				$transaction['tax_due_date_type_code'] = $dueDateCode;
			}
			$transactions[$category] = $transaction;
		}

		return $transactions;
	}

	/**
	 * Tell whether the VAT of an invoice line falls due on collection, i.e. whether its cash-ins are reported.
	 *
	 * @param Facture		$invoice	Invoice of the line
	 * @param FactureLigne	$line		Invoice line
	 * @return bool
	 */
	public static function isLineTaxedOnCollection($invoice, $line)
	{
		// A down payment is taxed on collection whatever the scheme (CGI art. 269-2), see isCashInReportDue()
		if ($invoice->type == Facture::TYPE_DEPOSIT) {
			return in_array((int) $line->product_type, array(0, 1), true);
		}
		if ((int) $line->product_type === 1) {
			return getDolGlobalString('TAX_MODE_SELL_SERVICE') == 'payment';
		}

		return ((int) $line->product_type === 0) && getDolGlobalString('TAX_MODE_SELL_PRODUCT') == 'payment';
	}

	/**
	 * Build the B2C payment of a Dolibarr payment, over the B2C invoices it settles.
	 *
	 * A settled amount is spread over the lines in proportion to their TTC; only the share of the lines
	 * whose VAT is due on collection is reported, summed per VAT rate.
	 *
	 * @param int								$date			Date of the payment (timestamp)
	 * @param array<int,array{invoice:Facture,amount:float}>	$allocations	Invoices settled and the TTC amount settled on each
	 * @return array<string,mixed>|null			Payment, null when nothing of it has to be reported
	 */
	public function buildB2CPayment($date, $allocations)
	{
		global $conf;

		$perRate = array();
		foreach ($allocations as $allocation) {
			$invoice = $allocation['invoice'];
			$totalTtc = 0.0;
			foreach ($invoice->lines as $line) {
				$totalTtc += (float) $line->total_ttc;
			}
			if (empty($totalTtc)) {
				continue;
			}
			foreach ($invoice->lines as $line) {
				if (!self::isLineTaxedOnCollection($invoice, $line)) {
					continue;
				}
				$rate = (string) price2num($line->tva_tx, 'MU');
				$perRate[$rate] = ($perRate[$rate] ?? 0.0) + (float) $allocation['amount'] * (float) $line->total_ttc / $totalTtc;
			}
		}

		$subtotals = array();
		foreach ($perRate as $rate => $amount) {
			if ((float) price2num($amount, 'MT') != 0) {
				$subtotals[] = array('tax_percent' => self::decimal((float) $rate, 'MU'), 'amount' => self::decimal($amount), 'currency_code' => $conf->currency);
			}
		}
		if (empty($subtotals)) {
			return null;
		}

		return array('date' => dol_print_date($date, '%Y-%m-%d', 'tzserver'), 'subtotals' => $subtotals);
	}

	/**
	 * Collect what a period holds to report: the B2C invoices, their payments, and the sales left aside.
	 *
	 * @param int	$dateStart	First day of the period (timestamp)
	 * @param int	$dateEnd	Last day of the period (timestamp)
	 * @param bool	$byPayment	True to take the invoices paid in the period instead of the ones dated in it
	 * @return array{invoices:array<int,array{invoice:Facture,transactions:array<string,array<string,mixed>>,sent:array<string,int>}>,payments:array<int,array{ref:string,date:int,allocations:array<int,array{invoice:Facture,amount:float}>,payment:?array<string,mixed>,sent:int}>,b2bint:Facture[]}|false
	 */
	public function collect($dateStart, $dateEnd, $byPayment = false)
	{
		$ids = $byPayment ? $this->fetchReportableInvoiceIdsPaidIn($dateStart, $dateEnd) : $this->fetchReportableInvoiceIds($dateStart, $dateEnd);
		if ($ids === false) {
			return false;
		}

		$einvoicing = new EInvoicing($this->db);
		$result = array('invoices' => array(), 'payments' => array(), 'b2bint' => array());
		foreach ($ids as $id) {
			$invoice = new Facture($this->db);
			if ($invoice->fetch($id) <= 0) {
				$this->errors[] = 'Invoice ' . $id . ' not found';
				continue;
			}
			$invoice->fetch_thirdparty();
			if (!self::isB2C($invoice)) {
				$result['b2bint'][$id] = $invoice;
				continue;
			}
			$sent = json_decode((string) $einvoicing->getExtraFieldValue($id, 'facture', self::PROP_TRANSACTIONS), true);
			$result['invoices'][$id] = array('invoice' => $invoice, 'transactions' => self::buildB2CTransactions($invoice), 'sent' => is_array($sent) ? $sent : array());

			if (!$einvoicing->isCashInReportDue($invoice)) {
				continue;
			}
			foreach ($einvoicing->getCashInPayments($id) as $paymentId => $payment) {
				if (!isset($result['payments'][$paymentId])) {
					$result['payments'][$paymentId] = array('ref' => $payment['ref'], 'date' => $payment['date'], 'allocations' => array(), 'payment' => null, 'sent' => (int) $einvoicing->getExtraFieldValue($paymentId, 'payment', self::PROP_PAYMENT));
				}
				$result['payments'][$paymentId]['allocations'][$id] = array('invoice' => $invoice, 'amount' => $payment['amount']);
			}
		}
		foreach ($result['payments'] as $paymentId => $payment) {
			$result['payments'][$paymentId]['payment'] = $this->buildB2CPayment($payment['date'], $payment['allocations']);
		}

		return $result;
	}

	/**
	 * Send the transactions of a B2C invoice that are not sent yet, and keep the ids the platform gave them.
	 *
	 * @param AbstractPDPProvider									$provider	Approved Platform
	 * @param array{invoice:Facture,transactions:array<string,array<string,mixed>>,sent:array<string,int>}	$entry	Entry of collect()
	 * @return int		Number of transactions sent, -1 on error (message in $this->errors)
	 */
	public function sendInvoice($provider, $entry)
	{
		$toSend = array_diff_key($entry['transactions'], $entry['sent']);
		if (empty($toSend)) {
			return 0;
		}
		$response = $provider->eReportingSendB2CTransactions($toSend);
		$ids = $this->idsFromResponse($response, count($toSend));
		if ($ids === null) {
			$this->errors[] = $entry['invoice']->ref . ': ' . self::responseMessage($response);
			return -1;
		}

		$sent = $entry['sent'] + array_combine(array_keys($toSend), $ids);
		$einvoicing = new EInvoicing($this->db);
		if ($einvoicing->insertOrUpdateExtraField($entry['invoice']->id, 'facture', self::PROP_TRANSACTIONS, json_encode($sent)) < 0) {
			$this->errors = array_merge($this->errors, $einvoicing->errors);
			return -1;
		}

		return count($toSend);
	}

	/**
	 * Send a B2C payment not sent yet, and keep the id the platform gave it.
	 *
	 * @param AbstractPDPProvider	$provider	Approved Platform
	 * @param int					$paymentId	Id of the Dolibarr payment
	 * @param array{ref:string,payment:?array<string,mixed>,sent:int}	$entry	Entry of collect()
	 * @return int		1 sent, 0 nothing to send, -1 on error (message in $this->errors)
	 */
	public function sendPayment($provider, $paymentId, $entry)
	{
		if (!empty($entry['sent']) || empty($entry['payment'])) {
			return 0;
		}
		$response = $provider->eReportingSendB2CPayments(array($entry['payment']));
		$ids = $this->idsFromResponse($response, 1);
		if ($ids === null) {
			$this->errors[] = $entry['ref'] . ': ' . self::responseMessage($response);
			return -1;
		}

		$einvoicing = new EInvoicing($this->db);
		if ($einvoicing->insertOrUpdateExtraField($paymentId, 'payment', self::PROP_PAYMENT, (string) $ids[0]) < 0) {
			$this->errors = array_merge($this->errors, $einvoicing->errors);
			return -1;
		}

		return 1;
	}

	/**
	 * Directory keeping the flux 10 files of a period and the log of their deposits.
	 *
	 * @param string	$kind		EInvoicingEReportingFlux10::KIND_*
	 * @param int		$dateStart	First second of the period
	 * @param int		$dateEnd	Last second of the period
	 * @return string
	 */
	public static function flux10Dir($kind, $dateStart, $dateEnd)
	{
		global $conf;

		return $conf->einvoicing->dir_output . '/ereporting/' . $kind . '_' . dol_print_date($dateStart, '%Y%m%d', 'tzserver') . '_' . dol_print_date($dateEnd, '%Y%m%d', 'tzserver');
	}

	/**
	 * Read the log of the flux 10 deposited for a period, oldest first.
	 *
	 * @param string	$kind		EInvoicingEReportingFlux10::KIND_*
	 * @param int		$dateStart	First second of the period
	 * @param int		$dateEnd	Last second of the period
	 * @return array<int,array{typecode:string,id:string,file:string,flowid:string,fingerprint:string,date:int,status:string}>
	 */
	public static function readFlux10Log($kind, $dateStart, $dateEnd)
	{
		$path = self::flux10Dir($kind, $dateStart, $dateEnd) . '/log.json';
		$log = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

		return is_array($log) ? $log : array();
	}

	/**
	 * Aggregate what a period holds and tell what to deposit for it.
	 *
	 * @param string	$kind		EInvoicingEReportingFlux10::KIND_*
	 * @param int		$dateStart	First second of the period
	 * @param int		$dateEnd	Last second of the period
	 * @return array{rows:array<string,array<string,mixed>>,refused:string[],fingerprint:string,log:array<int,array<string,mixed>>,typecode:string}|false	typecode empty when the platform already has these data
	 */
	public function prepareFlux10($kind, $dateStart, $dateEnd)
	{
		$isPayment = ($kind === EInvoicingEReportingFlux10::KIND_PAYMENT);
		$collected = $this->collect($dateStart, $dateEnd, $isPayment);
		if ($collected === false) {
			return false;
		}
		$refused = array();
		$rows = $isPayment ? EInvoicingEReportingFlux10::aggregatePayments($collected['payments'], $dateStart, $dateEnd, $refused) : EInvoicingEReportingFlux10::aggregateTransactions($collected['invoices'], $dateStart, $dateEnd);
		$fingerprint = EInvoicingEReportingFlux10::fingerprint($rows);

		// The last deposit the platform did not reject is the one the administration holds
		$log = self::readFlux10Log($kind, $dateStart, $dateEnd);
		$held = null;
		foreach ($log as $deposit) {
			if ($deposit['status'] !== 'Error') {
				$held = $deposit;
			}
		}
		$typecode = EInvoicingEReportingFlux10::TYPE_INITIAL;
		if ($held !== null) {
			$typecode = ($held['fingerprint'] === $fingerprint) ? '' : EInvoicingEReportingFlux10::TYPE_CORRECTIVE;
		}

		return array('rows' => $rows, 'refused' => $refused, 'fingerprint' => $fingerprint, 'log' => $log, 'typecode' => $typecode);
	}

	/**
	 * Build, validate and deposit the flux 10 of a period: IN the first time, RE when its data changed since.
	 *
	 * @param AbstractPDPProvider	$provider	Approved Platform
	 * @param string				$kind		EInvoicingEReportingFlux10::KIND_*
	 * @param int					$dateStart	First second of the period
	 * @param int					$dateEnd	Last second of the period
	 * @return int		1 deposited, 0 nothing to deposit, -1 on error (message in $this->errors)
	 */
	public function sendFlux10($provider, $kind, $dateStart, $dateEnd)
	{
		global $langs, $mysoc;

		// Rule G7.43: a period is reported once it is over
		if (dol_now() <= $dateEnd) {
			$this->errors[] = $langs->trans('EReportingPeriodNotOver');
			return -1;
		}
		$prepared = $this->prepareFlux10($kind, $dateStart, $dateEnd);
		if ($prepared === false) {
			return -1;
		}
		if ($prepared['typecode'] === '' || ($prepared['typecode'] === EInvoicingEReportingFlux10::TYPE_INITIAL && empty($prepared['rows']))) {
			return 0;
		}
		if ($prepared['typecode'] === EInvoicingEReportingFlux10::TYPE_CORRECTIVE && !$provider->eReportingAcceptsCorrective()) {
			$this->errors[] = $langs->trans('EReportingCorrectiveRefusedByAP');
			return -1;
		}
		$sender = $provider->eReportingSender();
		$header = array(
			'id' => $provider->generateUuidV4(),
			'typecode' => $prepared['typecode'],
			'datetime' => dol_now(),
			'sender_id' => (string) ($sender['id'] ?? ''),
			'sender_name' => (string) ($sender['name'] ?? ''),
			'issuer_id' => $provider->eReportingIssuerId(),
			'issuer_name' => (string) $mysoc->name,
		);
		$xml = EInvoicingEReportingFlux10::build($kind, $prepared['rows'], $dateStart, $dateEnd, $header);
		$errors = EInvoicingEReportingFlux10::validate($xml);
		if (!empty($errors)) {
			$this->errors = array_merge($this->errors, $errors);
			return -1;
		}

		$dir = self::flux10Dir($kind, $dateStart, $dateEnd);
		$file = 'flux10_' . $header['typecode'] . '_' . dol_print_date($header['datetime'], '%Y%m%d%H%M%S', 'tzserver') . '.xml';
		if (dol_mkdir($dir) < 0 || file_put_contents($dir . '/' . $file, $xml) === false) {
			$this->errors[] = $langs->trans('ErrorFailToCreateFile', $file);
			return -1;
		}
		$response = $provider->eReportingSendFlux10($dir . '/' . $file);
		$flowId = is_array($response['response']) ? (string) ($response['response']['flowId'] ?? '') : '';
		if (!in_array((int) $response['status_code'], array(200, 202), true) || $flowId === '') {
			$this->errors[] = $file . ': ' . self::responseMessage($response);
			return -1;
		}

		$log = $prepared['log'];
		$log[] = array('typecode' => $header['typecode'], 'id' => $header['id'], 'file' => $file, 'flowid' => $flowId, 'fingerprint' => $prepared['fingerprint'], 'date' => $header['datetime'], 'status' => 'Pending');

		return $this->writeFlux10Log($kind, $dateStart, $dateEnd, $log) ? 1 : -1;
	}

	/**
	 * Read again the acknowledgement of the deposits of a period still pending.
	 *
	 * @param AbstractPDPProvider	$provider	Approved Platform
	 * @param string				$kind		EInvoicingEReportingFlux10::KIND_*
	 * @param int					$dateStart	First second of the period
	 * @param int					$dateEnd	Last second of the period
	 * @return array<int,array<string,mixed>>	Log of the period
	 */
	public function refreshFlux10Status($provider, $kind, $dateStart, $dateEnd)
	{
		$log = self::readFlux10Log($kind, $dateStart, $dateEnd);
		$changed = false;
		foreach ($log as $i => $deposit) {
			if ($deposit['status'] === 'Pending') {
				$status = $provider->eReportingFlowStatus($deposit['flowid']);
				if ($status !== '' && $status !== 'Pending') {
					$log[$i]['status'] = $status;
					$changed = true;
				}
			}
		}
		if ($changed) {
			$this->writeFlux10Log($kind, $dateStart, $dateEnd, $log);
		}

		return $log;
	}

	/**
	 * Write the log of the flux 10 deposited for a period.
	 *
	 * @param string	$kind		EInvoicingEReportingFlux10::KIND_*
	 * @param int		$dateStart	First second of the period
	 * @param int		$dateEnd	Last second of the period
	 * @param array<int,array<string,mixed>>	$log	Log
	 * @return bool
	 */
	private function writeFlux10Log($kind, $dateStart, $dateEnd, $log)
	{
		global $langs;

		$dir = self::flux10Dir($kind, $dateStart, $dateEnd);
		if (dol_mkdir($dir) < 0 || file_put_contents($dir . '/log.json', json_encode($log, JSON_PRETTY_PRINT)) === false) {
			$this->errors[] = $langs->trans('ErrorFailToCreateFile', 'log.json');
			return false;
		}

		return true;
	}

	/**
	 * Read the ids the platform gave to the records sent, in the order they were sent.
	 *
	 * @param array{status_code:int,response:mixed}	$response	Answer of the platform
	 * @param int									$expected	Number of records sent
	 * @return int[]|null							Ids, null when the answer is not a success holding them all
	 */
	private function idsFromResponse($response, $expected)
	{
		if ((int) $response['status_code'] !== 200 || !is_array($response['response']) || !isset($response['response']['data'])) {
			return null;
		}
		$ids = array();
		foreach ((array) $response['response']['data'] as $record) {
			if (empty($record['id'])) {
				return null;
			}
			$ids[] = (int) $record['id'];
		}

		return (count($ids) === $expected) ? $ids : null;
	}

	/**
	 * Message of a failed answer of the platform.
	 *
	 * @param array{status_code:int,response:mixed}	$response	Answer of the platform
	 * @return string
	 */
	public static function responseMessage($response)
	{
		return is_string($response['response']) ? $response['response'] : (string) json_encode($response['response']);
	}

	/**
	 * Format an amount or a rate as the decimal string the platforms take.
	 *
	 * @param float		$value		Value
	 * @param string	$rounding	'MT' for an amount, 'MU' for a rate
	 * @return string
	 */
	private static function decimal($value, $rounding = 'MT')
	{
		return number_format((float) price2num($value, $rounding), 2, '.', '');
	}
}
