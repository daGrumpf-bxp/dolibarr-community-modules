<?php
/* Copyright (C) 2026		EsaLink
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
 * \file    einvoicing/class/utils/EReportingB2BInt.class.php
 * \ingroup einvoicing
 * \brief   E-reporting of the sales to foreign companies (B2B international): invoice data (flux 10.1) and
 *          cash-in data (flux 10.2), one entry per invoice, deposited in the same files as the B2C data.
 *
 * DGFiP external specifications v3.2 (general file 2.3.3, 3.7.3, 3.7.4; annexes 6 and 7). Only a sale to a
 * foreign company goes here: rule G6.28 forbids an individual in 10.1, B2C stays in 10.3 / 10.4.
 */


/**
 * Data of a B2B international invoice (flux 10.1) and of its cash-ins (flux 10.2).
 */
class EInvoicingEReportingB2BInt
{
	/** Seller or buyer identified by its SIREN (rule G2.19) */
	const SCHEME_SIREN = '0002';
	/** Company of another member state: its intra-community VAT number (rule G2.19) */
	const SCHEME_EU = '0223';
	/** Company outside the EU: country code and the first 16 characters of its name (rule G2.19) */
	const SCHEME_NON_EU = '0227';
	/** Profile of an invoice in a flux 10 (rule S1.12) */
	const PROFILE = 'urn.cpro.gouv.fr:1p0:ereporting';

	/** VAT rates a flux 10 accepts (rule G1.24): the French rates, mainland, Corsica and overseas departments */
	const FRENCH_VAT_RATES = array(0, 0.9, 1.05, 1.75, 2.1, 5.5, 7, 8.5, 9.2, 9.6, 10, 13, 19.6, 20, 20.6);


	/**
	 * Tell whether a rate is a French VAT rate (rule G1.24), i.e. not the VAT of another state.
	 *
	 * @param float|string	$rate	Rate of the line
	 * @return bool
	 */
	public static function isFrenchVatRate($rate)
	{
		foreach (self::FRENCH_VAT_RATES as $frenchRate) {
			if (abs((float) $rate - $frenchRate) < 0.0001) {
				return true;
			}
		}

		return false;
	}


	/**
	 * Identifier of the foreign buyer (TT-36, TT-37), as rule G2.19 defines it.
	 *
	 * @param Societe	$thirdparty		Buyer
	 * @return array{scheme:string,id:string}|null	null when the buyer cannot be identified (rule G6.28 makes it mandatory)
	 */
	public static function buyerIdentifier($thirdparty)
	{
		$country = strtoupper((string) $thirdparty->country_code);
		if ($thirdparty->isInEEC()) {
			// 0223: the intra-community VAT number, 18 characters at most, spaces removed
			$vat = strtoupper((string) preg_replace('/\s+/', '', (string) $thirdparty->tva_intra));
			return ($vat === '') ? null : array('scheme' => self::SCHEME_EU, 'id' => substr($vat, 0, 18));
		}
		// 0227 (outside the EU, Wallis and Futuna included): country code + first 16 characters of the name
		$name = trim((string) $thirdparty->name);
		if ($country === '' || $name === '') {
			return null;
		}

		return array('scheme' => self::SCHEME_NON_EU, 'id' => $country . mb_substr($name, 0, 16));
	}

	/**
	 * Build the flux 10.1 data of an invoice to a foreign company.
	 *
	 * Amounts in the invoice currency (TT-15), total VAT in euros (G6.23). A credit note keeps positive amounts,
	 * its type code (381, 503) telling it is one. Lines (TG-24) are left out: optional until 01/09/2027 (G6.15).
	 *
	 * @param Facture		$invoice	Customer invoice, its lines and thirdparty loaded
	 * @param CIIProtocol	$protocol	Gives the VAT category of a line and the billing frame, as for the e-invoice
	 * @param Societe		$seller		The company ($mysoc)
	 * @param DoliDB		$db			Database handler
	 * @param string[]		$errors		Filled with what keeps the invoice out of the report
	 * @return array<string,mixed>|null	null when the invoice cannot be reported
	 */
	public static function buildInvoice($invoice, $protocol, $seller, $db, &$errors = array())
	{
		global $conf;

		// Same type code as the e-invoice would carry (380, 381, 384, 386, 503...), rule G1.01
		$typeCode = einvoicingDocumentTypeCode($invoice, $db);
		if ($typeCode === null) {
			$errors[] = $invoice->ref . ': invoice type not reported';
			return null;
		}
		$buyer = self::buyerIdentifier($invoice->thirdparty);
		if ($buyer === null) {
			// Rule G6.28: the buyer identifier is mandatory; rule G2.19: VAT number (EU) or country and name (outside the EU)
			$errors[] = $invoice->ref . ': no VAT number (EU buyer) or no country and name (buyer outside the EU)';
			return null;
		}

		// Dolibarr stores a credit note with negative amounts: back to positive, the type code (381, 503) saying
		// it is a credit note (see above)
		$sign = (in_array($typeCode, array('381', '503'), true) && (float) $invoice->total_ht < 0) ? -1.0 : 1.0;
		// Amounts in the invoice currency when it is not the company one (multicurrency module)
		$useMulticurrency = isModEnabled('multicurrency') && !empty($invoice->multicurrency_code) && $invoice->multicurrency_code != $conf->currency;
		$currency = $useMulticurrency ? (string) $invoice->multicurrency_code : (string) $conf->currency;

		$hasProduct = false;
		$hasService = false;
		$subtotals = array();
		$tvaEur = 0.0;
		foreach ($invoice->lines as $line) {
			// Title, subtotal, free text: not an operation
			if (!in_array((int) $line->product_type, array(0, 1), true)) {
				continue;
			}
			// Goods and / or services: they set the VAT point code (TT-24, rule G1.67 / BT-8)
			$hasProduct = $hasProduct || ((int) $line->product_type === 0);
			$hasService = $hasService || ((int) $line->product_type === 1);
			$foreignVat = !self::isFrenchVatRate($line->tva_tx);
			if ($foreignVat) {
				// VAT of another state invoiced by the company: the HT amount alone, code S at 0 % (general file 2.3.3)
				$category = array('categoryVAT' => 'S', 'ExemptionReason' => '', 'ExemptionReasonCode' => '');
			} else {
				// French VAT, exemption or reverse charge: the same category and VATEX code as the e-invoice (TT-56, TT-59)
				try {
					$category = $protocol->getCategoryRate($line, $seller, $invoice);
				} catch (Exception $e) {
					$errors[] = $invoice->ref . ': ' . $e->getMessage();
					return null;
				}
			}
			$rate = $foreignVat ? '0' : (string) price2num($line->tva_tx, 'MU');
			// One subtotal per category, rate and exemption reason (TG-21, as the VAT breakdown of the invoice)
			$key = $category['categoryVAT'] . '|' . $rate . '|' . $category['ExemptionReasonCode'];
			if (!isset($subtotals[$key])) {
				$subtotals[$key] = array('code' => (string) $category['categoryVAT'], 'rate' => $rate, 'reason' => (string) $category['ExemptionReason'], 'reasoncode' => (string) $category['ExemptionReasonCode'], 'base' => 0.0, 'tax' => 0.0);
			}
			$subtotals[$key]['base'] += $sign * (float) ($useMulticurrency ? $line->multicurrency_total_ht : $line->total_ht);
			$subtotals[$key]['tax'] += $foreignVat ? 0.0 : $sign * (float) ($useMulticurrency ? $line->multicurrency_total_tva : $line->total_tva);
			// French VAT only, in the company currency (rule G6.23)
			$tvaEur += $foreignVat ? 0.0 : $sign * (float) $line->total_tva;
		}
		if (empty($subtotals)) {
			$errors[] = $invoice->ref . ': no line to report';
			return null;
		}

		$references = array();
		// Credit note or corrective invoice: reference of the invoice corrected (TT-30, TT-31)
		if ((int) $invoice->fk_facture_source > 0) {
			// Rule G1.32: a credit note or a corrective invoice names the invoice it corrects, with its date
			$source = new Facture($db);
			if ($source->fetch((int) $invoice->fk_facture_source) > 0) {
				$references[] = array('id' => (string) $source->ref, 'date' => dol_print_date($source->date, '%Y%m%d', 'tzserver'));
			}
		}

		// TT-51 = sum of the taxable amounts of the subtotals (rule G1.53, tolerance of 1 cent, in EUR only)
		$totalHt = 0.0;
		foreach ($subtotals as $subtotal) {
			$totalHt += $subtotal['base'];
		}

		return array(
			'id' => (string) $invoice->ref,
			'date' => dol_print_date($invoice->date, '%Y%m%d', 'tzserver'),
			'typecode' => $typeCode,
			'currency' => $currency,
			// TT-23 (optional): due date of the payment
			'duedate' => empty($invoice->date_lim_reglement) ? '' : dol_print_date($invoice->date_lim_reglement, '%Y%m%d', 'tzserver'),
			'duecode' => einvoicingVatPointDateCode($hasProduct, $hasService, $invoice->type == Facture::TYPE_DEPOSIT),
			// The frame the invoice was issued under, so that a later payment does not turn B1 into B2 and the period into a RE
			'process' => $protocol->getBillingProcessID($invoice, 0.0),
			'references' => $references,
			// Seller: SIREN (0002, TT-33), its VAT number (rule G2.33) and country
			'seller' => array('id' => (string) preg_replace('/\D/', '', (string) $seller->idprof1), 'vat' => strtoupper((string) preg_replace('/\s+/', '', (string) $seller->tva_intra)), 'country' => (string) $seller->country_code),
			// Buyer: identifier of rule G2.19 (0223 or 0227), its VAT number (rule G2.33 for 0223) and country (rule G2.01)
			'buyer' => array('scheme' => $buyer['scheme'], 'id' => $buyer['id'], 'vat' => strtoupper((string) preg_replace('/\s+/', '', (string) $invoice->thirdparty->tva_intra)), 'country' => strtoupper((string) $invoice->thirdparty->country_code)),
			'total_ht' => $totalHt,
			// Rule G6.23: the total VAT in euros, the company currency
			'total_tva_eur' => $tvaEur,
			'subtotals' => array_values($subtotals),
		);
	}

	/**
	 * Build the flux 10.2 data of the cash-ins of an invoice to a foreign company, one entry per payment.
	 *
	 * Only the share of the lines taxed on collection with a French VAT (general file 3.7.4, note 119): exempt,
	 * reverse-charged or foreign-VAT lines are left out. Amounts in euros (G6.27), one entry per cash-in (TG-34).
	 *
	 * @param EInvoicingEReporting	$ereporting	Collector, for the split of a payment over the VAT rates
	 * @param Facture				$invoice	Customer invoice
	 * @param array<int,array{ref:string,date:int,amount:float}>	$payments	Cash-ins and refunds of the invoice
	 * @param string[]				$errors		Filled with the refunds left out
	 * @return array<int,array<string,mixed>>	Entries by payment id
	 */
	public static function buildPayments($ereporting, $invoice, $payments, &$errors = array())
	{
		$entries = array();
		foreach ($payments as $paymentId => $payment) {
			$built = $ereporting->buildB2CPayment($payment['date'], array($invoice->id => array('invoice' => $invoice, 'amount' => $payment['amount'])));
			if ($built === null) {
				continue;
			}
			$subtotals = array();
			foreach ($built['subtotals'] as $subtotal) {
				// Rate 0: exemption or reverse charge, no VAT collected (note 119)
				if ((float) $subtotal['tax_percent'] <= 0) {
					continue;
				}
				// A refund gives a negative amount. The standard allows it (rule G7.07, annexe 6 v1.10), but the
				// flux 10 schematron 1.8.3 still applied by the platforms refuses it (rule G1.16): left out and
				// listed, as aggregatePayments() does for the B2C cash-ins, until the platforms apply version 1.2
				if ((float) price2num($subtotal['amount'], 'MT') <= 0) {
					$errors[] = $invoice->ref . ' ' . dol_print_date($payment['date'], '%Y%m%d', 'tzserver') . ' ' . $subtotal['tax_percent'] . '%: ' . $subtotal['amount'];
					continue;
				}
				$subtotals[] = $subtotal;
			}
			if (empty($subtotals)) {
				continue;
			}
			$entries[$paymentId] = array(
				'invoiceid' => (string) $invoice->ref,
				'invoicedate' => dol_print_date($invoice->date, '%Y%m%d', 'tzserver'),
				'date' => str_replace('-', '', (string) $built['date']),
				'timestamp' => (int) $payment['date'],
				'subtotals' => $subtotals,
			);
		}

		return $entries;
	}

	/**
	 * Append the flux 10.1 node of an invoice (TG-8), in the order of the DGFiP XSD.
	 *
	 * @param DOMDocument	$dom		Document
	 * @param DOMElement	$parent		TransactionsReport
	 * @param array<string,mixed>	$inv	Output of buildInvoice()
	 * @return void
	 */
	public static function appendInvoiceNode($dom, $parent, $inv)
	{
		$node = $parent->appendChild($dom->createElement('Invoice'));
		self::add($dom, $node, 'ID', $inv['id']);
		self::add($dom, $node, 'IssueDate', $inv['date']);
		self::add($dom, $node, 'TypeCode', $inv['typecode']);
		self::add($dom, $node, 'CurrencyCode', $inv['currency']);
		if ($inv['duedate'] !== '') {
			self::add($dom, $node, 'DueDate', $inv['duedate']);
		}
		if ($inv['duecode'] !== '') {
			self::add($dom, $node, 'TaxDueDateTypeCode', $inv['duecode']);
		}
		$process = $node->appendChild($dom->createElement('BusinessProcess'));
		self::add($dom, $process, 'ID', $inv['process']);
		self::add($dom, $process, 'TypeID', self::PROFILE);
		foreach ($inv['references'] as $reference) {
			$ref = $node->appendChild($dom->createElement('ReferencedDocument'));
			self::add($dom, $ref, 'ID', $reference['id']);
			self::add($dom, $ref, 'IssueDate', $reference['date']);
		}

		$seller = $node->appendChild($dom->createElement('Seller'));
		self::add($dom, $seller, 'CompanyId', $inv['seller']['id'])->setAttribute('schemeId', self::SCHEME_SIREN);
		if ($inv['seller']['vat'] !== '') {
			// Rule G2.33: mandatory for a seller identified by its SIREN
			self::add($dom, $seller, 'TaxRegistrationId', $inv['seller']['vat'])->setAttribute('qualifyingId', 'VAT');
		}
		$address = $seller->appendChild($dom->createElement('PostalAddress'));
		self::add($dom, $address, 'CountryId', $inv['seller']['country']);

		$buyer = $node->appendChild($dom->createElement('Buyer'));
		self::add($dom, $buyer, 'CompanyId', $inv['buyer']['id'])->setAttribute('schemeId', $inv['buyer']['scheme']);
		if ($inv['buyer']['vat'] !== '') {
			// Rule G2.33: mandatory for a buyer identified in 0223
			self::add($dom, $buyer, 'TaxRegistrationId', $inv['buyer']['vat'])->setAttribute('qualifyingId', 'VAT');
		}
		$address = $buyer->appendChild($dom->createElement('PostalAddress'));
		self::add($dom, $address, 'CountryId', $inv['buyer']['country']);

		$total = $node->appendChild($dom->createElement('MonetaryTotal'));
		self::add($dom, $total, 'TaxExclusiveAmount', self::decimal($inv['total_ht']));
		self::add($dom, $total, 'TaxAmount', self::decimal($inv['total_tva_eur']))->setAttribute('CurrencyCode', 'EUR');

		foreach ($inv['subtotals'] as $subtotal) {
			$sub = $node->appendChild($dom->createElement('TaxSubTotal'));
			self::add($dom, $sub, 'TaxableAmount', self::decimal($subtotal['base']));
			self::add($dom, $sub, 'TaxAmount', self::decimal($subtotal['tax']));
			$category = $sub->appendChild($dom->createElement('TaxCategory'));
			self::add($dom, $category, 'Code', $subtotal['code']);
			self::add($dom, $category, 'Percent', self::decimal((float) $subtotal['rate']));
			if ($subtotal['reason'] !== '') {
				self::add($dom, $category, 'TaxExemptionReason', mb_substr($subtotal['reason'], 0, 1024));
			}
			if ($subtotal['reasoncode'] !== '') {
				self::add($dom, $category, 'TaxExemptionReasonCode', $subtotal['reasoncode']);
			}
		}
	}

	/**
	 * Append the flux 10.2 node of a cash-in (TG-34), in the order of the DGFiP XSD.
	 *
	 * @param DOMDocument	$dom		Document
	 * @param DOMElement	$parent		PaymentsReport
	 * @param array<string,mixed>	$entry	Entry of buildPayments()
	 * @return void
	 */
	public static function appendPaymentNode($dom, $parent, $entry)
	{
		$node = $parent->appendChild($dom->createElement('Invoice'));
		self::add($dom, $node, 'InvoiceID', $entry['invoiceid']);
		self::add($dom, $node, 'IssueDate', $entry['invoicedate']);
		$payment = $node->appendChild($dom->createElement('Payment'));
		self::add($dom, $payment, 'Date', $entry['date']);
		foreach ($entry['subtotals'] as $subtotal) {
			$sub = $payment->appendChild($dom->createElement('SubTotals'));
			self::add($dom, $sub, 'TaxPercent', self::decimal((float) $subtotal['tax_percent']));
			self::add($dom, $sub, 'CurrencyCode', $subtotal['currency_code']);
			self::add($dom, $sub, 'Amount', self::decimal((float) $subtotal['amount']));
		}
	}

	/**
	 * Append a child element holding a text.
	 *
	 * @param DOMDocument	$dom		Document
	 * @param DOMNode		$parent		Parent
	 * @param string		$name		Element name
	 * @param string		$value		Text
	 * @return DOMElement
	 */
	private static function add($dom, $parent, $name, $value)
	{
		$element = $dom->createElement($name);
		$element->appendChild($dom->createTextNode((string) $value));
		$parent->appendChild($element);

		return $element;
	}

	/**
	 * Format an amount or a rate with 2 decimals and a dot (rule G1.14).
	 *
	 * @param float		$value		Value
	 * @return string
	 */
	private static function decimal($value)
	{
		return number_format((float) price2num($value, 'MT'), 2, '.', '');
	}
}
