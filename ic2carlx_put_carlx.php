<?php

// echo 'SYNTAX: path/to/php ic2carlx.php, e.g., $ sudo /opt/rh/php55/root/usr/bin/php ic2carlx.php\n';
// 
// TO DO: logging
// TO DO: capture other patron api errors, e.g., org.hibernate.exception.ConstraintViolationException: could not execute statement; No matching records found
// TO DO: for patron data privacy, kill data files when actions are complete

//////////////////// CONFIGURATION ////////////////////

//require_once 'Log.php';

date_default_timezone_set('America/Chicago');
$startTime = microtime(true);

$configArray		= parse_ini_file('../config.pwd.ini', true, INI_SCANNER_RAW);
$patronApiWsdl		= $configArray['Catalog']['patronApiWsdl'];
$patronApiDebugMode	= $configArray['Catalog']['patronApiDebugMode'];
$patronApiReportMode	= $configArray['Catalog']['patronApiReportMode'];
$reportPath		= '../data/';

//////////////////// FUNCTIONS ////////////////////

// Set error reporting to include warnings
error_reporting(E_ALL);

function callAPI($wsdl, $requestName, $request, $tag, $client = null) {
//	$logger = Log::singleton('file', $reportPath . 'ic2carlx.log');
//echo "REQUEST:\n" . var_dump($request) ."\n";
	$connectionPassed = false;
	$numTries = 0;
	$result = new stdClass();
	$result->response = "";
	while (!$connectionPassed && $numTries < 2) {
		unset($result->success, $result->error, $result->soapFault);
		$result->response = "";
		try {
			if (($client ?? null) === null) { // client is either not set or is null
				$client = new SOAPClient($wsdl, array('connection_timeout' => 1, 'features' => SOAP_WAIT_ONE_WAY_CALLS, 'trace' => 1));
			}
			$result->response = $client->$requestName($request);
//echo "REQUEST:\n" . $client->__getLastRequest() . "\n";
			$connectionPassed = true;
			if (is_null($result->response)) {$result->response = $client->__getLastResponse();}
			if (!empty($result->response)) {
				$result->success = false;
				$statusMessages = array();
				if (gettype($result->response) == 'object') {
					$responseStatuses = isset($result->response->ResponseStatuses->ResponseStatus) ? $result->response->ResponseStatuses->ResponseStatus : array();
					if (!is_array($responseStatuses)) {
						$responseStatuses = array($responseStatuses);
					}
					$result->success = count($responseStatuses) > 0;
					foreach ($responseStatuses as $responseStatus) {
						$shortMessage = is_object($responseStatus) && isset($responseStatus->ShortMessage) ? (string)$responseStatus->ShortMessage : '';
						if ($shortMessage !== 'Successful operation') {
							$result->success = false;
							$longMessage = is_object($responseStatus) && isset($responseStatus->LongMessage) ? (string)$responseStatus->LongMessage : '';
							$statusMessages[] = trim($longMessage . ' ' . $shortMessage);
						}
					}
				} else if (gettype($result->response) == 'string') {
					preg_match_all('/<(?:[A-Za-z0-9_.-]+:)?ShortMessage\b[^>]*>(.*?)<\/(?:[A-Za-z0-9_.-]+:)?ShortMessage\s*>/is', $result->response, $shortMessages);
					preg_match_all('/<(?:[A-Za-z0-9_.-]+:)?LongMessage\b[^>]*>(.*?)<\/(?:[A-Za-z0-9_.-]+:)?LongMessage\s*>/is', $result->response, $longMessages);
					$result->success = !empty($shortMessages[1]);
					foreach ($shortMessages[1] as $index => $shortMessage) {
						if (trim(strip_tags($shortMessage)) !== 'Successful operation') {
							$result->success = false;
							$longMessage = isset($longMessages[1][$index]) ? strip_tags($longMessages[1][$index]) : '';
							$statusMessages[] = trim($longMessage . ' ' . strip_tags($shortMessage));
						}
					}
				}
				if(!$result->success) {
					$result->error = "ERROR: " . $tag . " : " . implode(' | ', $statusMessages);
				}
			} else {
				$result->error = "ERROR: " . $tag . " : No SOAP response from API.";
			}
		} catch (SoapFault $e) {
			$result->success = false;
			if ($numTries >= 1) {
				$result->error = "EXCEPTION: " . $tag . " : " . $e->getMessage();
				$result->soapFault = array(
					'faultcode' => $e->faultcode,
					'faultstring' => $e->faultstring,
					'detail' => $e->detail
				);
			}
		} finally {
			unset($client); // Ensure the SOAP client is unset to free resources
		}
		$numTries++;
	}
	if (isset($result->error)) {
		echo "$result->error\n";
//		$logger->log("$result->error");
	} else {
		echo "SUCCESS: " . $tag . "\n";
	}
	return $result;
}

// create cryptographically secure random password for new patron that is 6 characters long and is composed of hexadecimal characters 0-9 and a-f
function createRandomPIN(): string {
	return bin2hex(random_bytes(3));
}

function getRecords($filename) {
	$fhnd = fopen($filename, 'r');
	if ($fhnd) {
		$header = fgetcsv($fhnd);
		while ($row = fgetcsv($fhnd)) {
			yield array_combine($header, $row);
		}
		fclose($fhnd);
	}
}

function sendEmail($subject, $body, $recipients, $attachmentPath = null) {
	$to = is_array($recipients) ? implode(',', $recipients) : $recipients;
	$headers = "From: noreply-connected@nashville.gov\r\n";

	// Verify if the mail server is actually responding
	$host = ini_get('SMTP') ?: 'localhost';
	$port = (int)(ini_get('smtp_port') ?: 25);
	$mailerActive = false;
	$connection = @fsockopen($host, $port, $errno, $errstr, 1);
	if (is_resource($connection)) {
		$mailerActive = true;
		fclose($connection);
	}

	if ($attachmentPath && file_exists($attachmentPath)) {
		$file = file_get_contents($attachmentPath);
		$filename = basename($attachmentPath);
		$boundary = md5(time());
		$headers .= "MIME-Version: 1.0\r\n";
		$headers .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n";
		$message = "--{$boundary}\r\n";
		$message .= "Content-Type: text/plain; charset=\"utf-8\"\r\n";
		$message .= "Content-Transfer-Encoding: 7bit\r\n\r\n";
		$message .= $body . "\r\n";
		$message .= "--{$boundary}\r\n";
		$message .= "Content-Type: text/plain; name=\"{$filename}\"\r\n";
		$message .= "Content-Disposition: attachment; filename=\"{$filename}\"\r\n";
		$message .= "Content-Transfer-Encoding: base64\r\n\r\n";
		$message .= chunk_split(base64_encode($file)) . "\r\n";
		$message .= "--{$boundary}--";
		$mailSent = mail($to, $subject, $message, $headers);
	} else {
		$mailSent = mail($to, $subject, $body, $headers);
	}

	if ($mailSent) {
		if ($mailerActive) {
			echo "Email sent successfully to: $to\n";
		} else {
			echo "Warning: Email accepted by local mailer, but the SMTP server at $host:$port is not responding. The mail is likely queued and will be sent once the mail server (Postfix) is back online. Recipient: $to\n";
		}
	} else {
		echo "Failed to send email to: $to. The local mailer rejected the message.\n";
	}
	return $mailSent;
}

