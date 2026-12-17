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
 * \file    einvoicing/class/utils/EReportingFlux10.class.php
 * \ingroup einvoicing
 * \brief   Build the aggregated e-reporting file (flux 10.3 / 10.4) of a period, and validate it against the DGFiP XSD.
 *
 * The aggregated path: the module aggregates the data collected by EInvoicingEReporting and deposits the
 * flux 10 itself (flowSyntax FRR), as any XP Z12-013 platform takes it.
 */

require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';
dol_include_once('einvoicing/class/utils/EReportingB2BInt.class.php');


/**
 * Aggregated flux 10 of a period: B2C transactions (10.3) or their cash-ins (10.4).
 */
class EInvoicingEReportingFlux10
{
	/** Transactions report (flux 10.3) */
	const KIND_TRANSACTION = 'transaction';
	/** Payments report (flux 10.4) */
	const KIND_PAYMENT = 'payment';

	/** Initial transmission of a period (rule G8.01) */
	const TYPE_INITIAL = 'IN';
	/** Corrective transmission, replacing all the data of the period (rule G8.01) */
	const TYPE_CORRECTIVE = 'RE';


	/**
	 * Transmission period holding a date, by VAT regime (DGFiP external specifications v3.2, table 13).
	 *
	 * @param string	$regime		'monthly', 'quarterly', 'simplified' or 'vat_exemption'
	 * @param string	$kind		self::KIND_TRANSACTION or self::KIND_PAYMENT
	 * @param int		$date		Any day of the period (timestamp)
	 * @return array{0:int,1:int}|null	First and last second of the period, null for an unknown regime
	 */
	public static function getPeriod($regime, $kind, $date)
	{
		$year = (int) dol_print_date($date, '%Y', 'tzserver');
		$month = (int) dol_print_date($date, '%m', 'tzserver');
		$day = (int) dol_print_date($date, '%d', 'tzserver');
		$lastDay = (int) dol_print_date(dol_get_last_day($year, $month), '%d', 'tzserver');

		if ($regime === 'monthly' && $kind === self::KIND_TRANSACTION) {
			// Réel normal mensuel: transactions by decade (1-10, 11-20, 21-end of month)
			$first = ($day <= 10) ? 1 : (($day <= 20) ? 11 : 21);
			$last = ($first === 21) ? $lastDay : $first + 9;

			return array(dol_mktime(0, 0, 0, $month, $first, $year), dol_mktime(23, 59, 59, $month, $last, $year));
		}
		if (in_array($regime, array('monthly', 'quarterly', 'simplified'), true)) {
			return array(dol_mktime(0, 0, 0, $month, 1, $year), dol_mktime(23, 59, 59, $month, $lastDay, $year));
		}
		if ($regime === 'vat_exemption') {
			// Franchise en base: by civil bimester (January-February, March-April...)
			$firstMonth = $month - (($month - 1) % 2);
			$lastDayOfBimester = (int) dol_print_date(dol_get_last_day($year, $firstMonth + 1), '%d', 'tzserver');

			return array(dol_mktime(0, 0, 0, $firstMonth, 1, $year), dol_mktime(23, 59, 59, $firstMonth + 1, $lastDayOfBimester, $year));
		}

		return null;
	}

	/**
	 * Aggregate the B2C transactions of a period per day, category and VAT option (TG-31), split by rate.
	 *
	 * @param array<int,array{invoice:Facture,transactions:array<string,array<string,mixed>>}>	$invoices	Entry 'invoices' of EInvoicingEReporting::collect()
	 * @param int	$dateStart	First second of the period
	 * @param int	$dateEnd	Last second of the period
	 * @return array<string,array{date:string,category:string,duecode:string,currency:string,count:int,rates:array<string,array{ht:float,tva:float}>}>
	 */
	public static function aggregateTransactions($invoices, $dateStart, $dateEnd)
	{
		$rows = array();
		foreach ($invoices as $entry) {
			$invoiceDate = (int) $entry['invoice']->date;
			if ($invoiceDate < $dateStart || $invoiceDate > $dateEnd) {
				continue;
			}
			foreach ($entry['transactions'] as $transaction) {
				$date = str_replace('-', '', (string) $transaction['date']);
				$dueCode = (string) ($transaction['tax_due_date_type_code'] ?? '');
				$key = $date . '|' . $transaction['category_code'] . '|' . $dueCode;
				if (!isset($rows[$key])) {
					$rows[$key] = array('date' => $date, 'category' => (string) $transaction['category_code'], 'duecode' => $dueCode, 'currency' => (string) $transaction['currency'], 'count' => 0, 'rates' => array());
				}
				$rows[$key]['count']++;
				foreach ($transaction['tax_subtotals'] as $subtotal) {
					$rate = (string) $subtotal['tax_percent'];
					if (!isset($rows[$key]['rates'][$rate])) {
						$rows[$key]['rates'][$rate] = array('ht' => 0.0, 'tva' => 0.0);
					}
					$rows[$key]['rates'][$rate]['ht'] += (float) $subtotal['taxable_amount'];
					$rows[$key]['rates'][$rate]['tva'] += (float) $subtotal['tax_total'];
				}
			}
		}
		ksort($rows);

		return $rows;
	}

	/**
	 * Aggregate the cash-ins of a period per day (TG-37), split by rate.
	 *
	 * A cash-in amount may not be negative (rule G1.16): a day and rate whose refunds exceed the cash-ins is
	 * left out and returned in $refused, for the user to see.
	 *
	 * @param array<int,array{ref:string,date:int,payment:?array<string,mixed>}>	$payments	Entry 'payments' of EInvoicingEReporting::collect()
	 * @param int		$dateStart	First second of the period
	 * @param int		$dateEnd	Last second of the period
	 * @param string[]	$refused	Filled with the days and rates left out
	 * @return array<string,array{date:string,currency:string,rates:array<string,float>}>
	 */
	public static function aggregatePayments($payments, $dateStart, $dateEnd, &$refused = array())
	{
		$rows = array();
		foreach ($payments as $entry) {
			if (empty($entry['payment']) || (int) $entry['date'] < $dateStart || (int) $entry['date'] > $dateEnd) {
				continue;
			}
			$date = str_replace('-', '', (string) $entry['payment']['date']);
			foreach ($entry['payment']['subtotals'] as $subtotal) {
				if (!isset($rows[$date])) {
					$rows[$date] = array('date' => $date, 'currency' => (string) $subtotal['currency_code'], 'rates' => array());
				}
				$rate = (string) $subtotal['tax_percent'];
				$rows[$date]['rates'][$rate] = ($rows[$date]['rates'][$rate] ?? 0.0) + (float) $subtotal['amount'];
			}
		}
		foreach ($rows as $date => $row) {
			foreach ($row['rates'] as $rate => $amount) {
				if ((float) price2num($amount, 'MT') <= 0) {
					$refused[] = $date . ' ' . $rate . '%: ' . self::decimal($amount);
					unset($rows[$date]['rates'][$rate]);
				}
			}
			if (empty($rows[$date]['rates'])) {
				unset($rows[$date]);
			}
		}
		ksort($rows);

		return $rows;
	}

	/**
	 * Build the flux 10 XML of a period.
	 *
	 * @param string	$kind		self::KIND_TRANSACTION or self::KIND_PAYMENT
	 * @param array<string,array<string,mixed>>	$rows	Output of aggregateTransactions() or aggregatePayments()
	 * @param int		$dateStart	First second of the period
	 * @param int		$dateEnd	Last second of the period
	 * @param array{id:string,typecode:string,datetime:int,sender_id:string,sender_name:string,sender_scheme?:string,sender_role?:string,issuer_id:string,issuer_name:string,issuer_uri?:string}	$header	Transmission header
	 * @param array<int|string,array<string,mixed>>	$unitary	B2B international entries: invoices (10.1) or their cash-ins (10.2), see EInvoicingEReportingB2BInt
	 * @return string	XML
	 */
	public static function build($kind, $rows, $dateStart, $dateEnd, $header, $unitary = array())
	{
		$dom = new DOMDocument('1.0', 'UTF-8');
		$dom->formatOutput = true;
		$report = $dom->appendChild($dom->createElement('Report'));

		$document = $report->appendChild($dom->createElement('ReportDocument'));
		self::add($dom, $document, 'Id', $header['id']);
		$issue = $document->appendChild($dom->createElement('IssueDateTime'));
		self::add($dom, $issue, 'DateTimeString', dol_print_date($header['datetime'], '%Y%m%d%H%M%S', 'tzserver'));
		self::add($dom, $document, 'TypeCode', $header['typecode']);
		// TG-3: who deposits the file, as the provider says (eReportingSender()). TG-5: the company, SIREN in 0002
		// (G6.26), role SE (G7.52), with its electronic address in TG-6 when it has one (optional, 0..1).
		$parties = array(
			'Sender' => array('sender', (string) ($header['sender_scheme'] ?? '0238'), (string) ($header['sender_role'] ?? 'WK'), ''),
			'Issuer' => array('issuer', '0002', 'SE', (string) ($header['issuer_uri'] ?? '')),
		);
		foreach ($parties as $tag => $def) {
			$party = $document->appendChild($dom->createElement($tag));
			self::add($dom, $party, 'Id', $header[$def[0] . '_id'])->setAttribute('schemeId', $def[1]);
			self::add($dom, $party, 'Name', $header[$def[0] . '_name']);
			self::add($dom, $party, 'RoleCode', $def[2]);
			if ($def[3] !== '') {
				// TT-11 / TT-16: no schemeId attribute on URIID in the DGFiP XSD
				$uri = $party->appendChild($dom->createElement('URIUniversalCommunication'));
				self::add($dom, $uri, 'URIID', $def[3]);
			}
		}

		$body = $report->appendChild($dom->createElement($kind === self::KIND_PAYMENT ? 'PaymentsReport' : 'TransactionsReport'));
		$period = $body->appendChild($dom->createElement('ReportPeriod'));
		self::add($dom, $period, 'StartDate', dol_print_date($dateStart, '%Y%m%d', 'tzserver'));
		self::add($dom, $period, 'EndDate', dol_print_date($dateEnd, '%Y%m%d', 'tzserver'));

		// 10.1 / 10.2 (Invoice) come before 10.3 / 10.4 (Transactions) in the same report (XSD order, rule G6.29)
		foreach ($unitary as $entry) {
			if ($kind === self::KIND_PAYMENT) {
				EInvoicingEReportingB2BInt::appendPaymentNode($dom, $body, $entry);
			} else {
				EInvoicingEReportingB2BInt::appendInvoiceNode($dom, $body, $entry);
			}
		}

		foreach ($rows as $row) {
			$transactions = $body->appendChild($dom->createElement('Transactions'));
			if ($kind === self::KIND_PAYMENT) {
				$payment = $transactions->appendChild($dom->createElement('Payment'));
				self::add($dom, $payment, 'Date', $row['date']);
				foreach ($row['rates'] as $rate => $amount) {
					$subtotal = $payment->appendChild($dom->createElement('SubTotals'));
					self::add($dom, $subtotal, 'TaxPercent', self::decimal((float) $rate));
					self::add($dom, $subtotal, 'CurrencyCode', $row['currency']);
					self::add($dom, $subtotal, 'Amount', self::decimal($amount));
				}
				continue;
			}
			$totalHt = 0.0;
			$totalTva = 0.0;
			foreach ($row['rates'] as $amounts) {
				$totalHt += $amounts['ht'];
				$totalTva += $amounts['tva'];
			}
			self::add($dom, $transactions, 'Date', $row['date']);
			self::add($dom, $transactions, 'TransactionsCurrency', $row['currency']);
			if ($row['duecode'] !== '') {
				self::add($dom, $transactions, 'TaxDueDateTypeCode', $row['duecode']);
			}
			self::add($dom, $transactions, 'CategoryCode', $row['category']);
			self::add($dom, $transactions, 'TaxExclusiveAmount', self::decimal($totalHt));
			self::add($dom, $transactions, 'TaxTotal', self::decimal($totalTva));
			self::add($dom, $transactions, 'TransactionsCount', (string) $row['count']);
			foreach ($row['rates'] as $rate => $amounts) {
				$subtotal = $transactions->appendChild($dom->createElement('TaxSubtotal'));
				self::add($dom, $subtotal, 'TaxPercent', self::decimal((float) $rate));
				self::add($dom, $subtotal, 'TaxableAmount', self::decimal($amounts['ht']));
				self::add($dom, $subtotal, 'TaxTotal', self::decimal($amounts['tva']));
			}
		}

		return (string) $dom->saveXML();
	}

	/**
	 * Validate a flux 10 against the DGFiP XSD shipped with the module.
	 *
	 * @param string	$xml	Flux 10
	 * @return string[]	Errors, empty when the file is valid
	 */
	public static function validate($xml)
	{
		$previous = libxml_use_internal_errors(true);
		libxml_clear_errors();
		$dom = new DOMDocument();
		$errors = array();
		if (!$dom->loadXML($xml) || !$dom->schemaValidate(dirname(__DIR__, 2) . '/xsd/flux10/ereporting.xsd')) {
			foreach (libxml_get_errors() as $error) {
				$errors[] = 'Line ' . $error->line . ': ' . trim($error->message);
			}
			if (empty($errors)) {
				$errors[] = 'Invalid XML';
			}
		}
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		return $errors;
	}

	/**
	 * Fingerprint of the data of a report, to tell whether a period changed since it was sent.
	 *
	 * @param array<string,array<string,mixed>>	$rows	Output of aggregateTransactions() or aggregatePayments()
	 * @param array<int|string,array<string,mixed>>	$unitary	B2B international entries of the period
	 * @return string
	 */
	public static function fingerprint($rows, $unitary = array())
	{
		// Same fingerprint as before for a period without B2B international entry: no RE for the periods already sent
		return hash('sha256', (string) json_encode(empty($unitary) ? $rows : array($rows, $unitary)));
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
