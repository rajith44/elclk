<?php
namespace Opencart\Catalog\Model\Marketing;

class Newsletter extends \Opencart\System\Engine\Model {
	/**
	 * Add Subscriber
	 *
	 * @param array $data
	 * @return int
	 */
	public function addSubscriber(array $data): int {
		$this->db->query("INSERT INTO `" . DB_PREFIX . "newsletter_subscriber` SET 
			`email` = '" . $this->db->escape($data['email']) . "',
			`name` = '" . $this->db->escape($data['name'] ?? '') . "',
			`status` = '" . (int)($data['status'] ?? 1) . "',
			`date_added` = NOW(),
			`date_modified` = NOW()
			ON DUPLICATE KEY UPDATE 
			`name` = '" . $this->db->escape($data['name'] ?? '') . "',
			`status` = '" . (int)($data['status'] ?? 1) . "',
			`date_modified` = NOW()");

		return $this->db->getLastId();
	}

	/**
	 * Get Subscriber by Email
	 *
	 * @param string $email
	 * @return array
	 */
	public function getSubscriberByEmail(string $email): array {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "newsletter_subscriber` WHERE `email` = '" . $this->db->escape($email) . "'");

		return $query->row;
	}

	/**
	 * Delete Subscriber
	 *
	 * @param int $subscriber_id
	 * @return void
	 */
	public function deleteSubscriber(int $subscriber_id): void {
		$this->db->query("DELETE FROM `" . DB_PREFIX . "newsletter_subscriber` WHERE `subscriber_id` = '" . (int)$subscriber_id . "'");
	}

	/**
	 * Set Status
	 *
	 * Subscribes (1) or unsubscribes (0) an address, creating the row if needed.
	 * A blank name never overwrites a stored one.
	 *
	 * @param string $email
	 * @param int $status
	 * @param string $name
	 * @return void
	 */
	public function setStatus(string $email, int $status, string $name = ''): void {
		$email = oc_strtolower(trim($email));

		if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return;
		}

		$name = oc_substr(trim($name), 0, 64);

		$this->db->query("INSERT INTO `" . DB_PREFIX . "newsletter_subscriber` SET `email` = '" . $this->db->escape($email) . "', `name` = '" . $this->db->escape($name) . "', `status` = '" . (int)$status . "', `date_added` = NOW(), `date_modified` = NOW() ON DUPLICATE KEY UPDATE `status` = '" . (int)$status . "', `name` = IF('" . $this->db->escape($name) . "' = '', `name`, '" . $this->db->escape($name) . "'), `date_modified` = NOW()");
	}

	/**
	 * Unsubscribe Everywhere
	 *
	 * Marks the address unsubscribed and clears the other opt-in records that feed it,
	 * so a later import or campaign cannot re-add it.
	 *
	 * @param string $email
	 * @return void
	 */
	public function unsubscribeEverywhere(string $email): void {
		$this->setStatus($email, 0);

		$this->db->query("UPDATE `" . DB_PREFIX . "customer` SET `newsletter` = '0' WHERE LCASE(`email`) = '" . $this->db->escape(oc_strtolower($email)) . "'");

		$journal3 = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . 'journal3_newsletter') . "'");

		if ($journal3->num_rows) {
			$this->db->query("DELETE FROM `" . DB_PREFIX . "journal3_newsletter` WHERE LCASE(`email`) = '" . $this->db->escape(oc_strtolower($email)) . "'");
		}
	}

	/**
	 * Verify Unsubscribe Code
	 *
	 * Codes are an HMAC of the address, signed with the key the admin side creates.
	 *
	 * @param string $email
	 * @param string $code
	 * @return bool
	 */
	public function verifyUnsubscribeCode(string $email, string $code): bool {
		$query = $this->db->query("SELECT `value` FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = 'newsletter' AND `key` = 'newsletter_secret'");

		if (!$query->num_rows || !$query->row['value']) {
			return false;
		}

		return hash_equals(hash_hmac('sha256', oc_strtolower($email), $query->row['value']), $code);
	}
}

