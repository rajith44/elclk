<?php
namespace Opencart\Admin\Model\Marketing;

class Newsletter extends \Opencart\System\Engine\Model {
	/**
	 * Add Campaign
	 *
	 * @param array $data
	 * @return int
	 */
	public function addCampaign(array $data): int {
		$this->db->query("INSERT INTO `" . DB_PREFIX . "newsletter_campaign` SET 
			`name` = '" . $this->db->escape($data['name']) . "',
			`send_to_type` = '" . $this->db->escape($data['send_to_type'] ?? 'subscribers') . "',
			`customer_group_ids` = '" . $this->db->escape($data['customer_group_ids'] ?? '') . "',
			`custom_emails` = '" . $this->db->escape($data['custom_emails'] ?? '') . "',
			`subject` = '" . $this->db->escape($data['subject']) . "',
			`message` = '" . $this->db->escape($data['message']) . "',
			`product_ids` = '" . $this->db->escape($data['product_ids']) . "',
			`status` = '" . (int)$data['status'] . "',
			`date_created` = NOW()");

		return $this->db->getLastId();
	}

	/**
	 * Edit Campaign
	 *
	 * @param int $campaign_id
	 * @param array $data
	 * @return void
	 */
	public function editCampaign(int $campaign_id, array $data): void {
		$this->db->query("UPDATE `" . DB_PREFIX . "newsletter_campaign` SET 
			`name` = '" . $this->db->escape($data['name']) . "',
			`send_to_type` = '" . $this->db->escape($data['send_to_type'] ?? 'subscribers') . "',
			`customer_group_ids` = '" . $this->db->escape($data['customer_group_ids'] ?? '') . "',
			`custom_emails` = '" . $this->db->escape($data['custom_emails'] ?? '') . "',
			`subject` = '" . $this->db->escape($data['subject']) . "',
			`message` = '" . $this->db->escape($data['message']) . "',
			`product_ids` = '" . $this->db->escape($data['product_ids']) . "',
			`status` = '" . (int)$data['status'] . "'
			WHERE `campaign_id` = '" . (int)$campaign_id . "'");
	}

	/**
	 * Get Campaign
	 *
	 * @param int $campaign_id
	 * @return array
	 */
	public function getCampaign(int $campaign_id): array {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "newsletter_campaign` WHERE `campaign_id` = '" . (int)$campaign_id . "'");

		return $query->row;
	}

	/**
	 * Get Campaigns
	 *
	 * @return array
	 */
	public function getCampaigns(): array {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "newsletter_campaign` ORDER BY `date_created` DESC");

		return $query->rows;
	}

	/**
	 * Delete Campaign
	 *
	 * @param int $campaign_id
	 * @return void
	 */
	public function deleteCampaign(int $campaign_id): void {
		$this->db->query("DELETE FROM `" . DB_PREFIX . "newsletter_campaign` WHERE `campaign_id` = '" . (int)$campaign_id . "'");
	}

	/**
	 * Update Campaign Stats
	 *
	 * @param int $campaign_id
	 * @param int $total_sent
	 * @param int $total_failed
	 * @return void
	 */
	public function updateCampaignStats(int $campaign_id, int $total_sent, int $total_failed): void {
		$this->db->query("UPDATE `" . DB_PREFIX . "newsletter_campaign` SET 
			`total_sent` = `total_sent` + '" . (int)$total_sent . "',
			`total_failed` = `total_failed` + '" . (int)$total_failed . "',
			`date_sent` = NOW()
			WHERE `campaign_id` = '" . (int)$campaign_id . "'");
	}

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
	 * Get Subscribers
	 *
	 * @param array $data
	 * @return array
	 */
	public function getSubscribers(array $data = []): array {
		$sql = "SELECT * FROM `" . DB_PREFIX . "newsletter_subscriber` WHERE 1";

		if (isset($data['status'])) {
			$sql .= " AND `status` = '" . (int)$data['status'] . "'";
		}

		$sql .= " ORDER BY `date_added` DESC";

		$query = $this->db->query($sql);

		return $query->rows;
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
	 * Get Recipients
	 *
	 * Resolves a campaign's audience. Customer audiences only include customers who
	 * opted in, and every audience excludes addresses that have unsubscribed.
	 *
	 * @param array $campaign
	 * @return array
	 */
	public function getRecipients(array $campaign): array {
		$send_to_type = $campaign['send_to_type'] ?? 'subscribers';

		$recipients = [];

		if ($send_to_type == 'all_customers' || $send_to_type == 'customer_groups') {
			$sql = "SELECT `email`, CONCAT(`firstname`, ' ', `lastname`) AS `name` FROM `" . DB_PREFIX . "customer` WHERE `status` = '1' AND `newsletter` = '1'";

			if ($send_to_type == 'customer_groups') {
				$customer_group_ids = $campaign['customer_group_ids'] ? json_decode($campaign['customer_group_ids'], true) : [];

				if (!$customer_group_ids) {
					return [];
				}

				$sql .= " AND `customer_group_id` IN (" . implode(',', array_map('intval', $customer_group_ids)) . ")";
			}

			$recipients = $this->db->query($sql)->rows;
		} elseif ($send_to_type == 'custom') {
			foreach (explode(',', (string)($campaign['custom_emails'] ?? '')) as $email) {
				$recipients[] = [
					'email' => trim($email),
					'name'  => ''
				];
			}
		} else {
			$recipients = $this->db->query("SELECT `email`, `name` FROM `" . DB_PREFIX . "newsletter_subscriber` WHERE `status` = '1'")->rows;
		}

		$unsubscribed = [];

		$query = $this->db->query("SELECT `email` FROM `" . DB_PREFIX . "newsletter_subscriber` WHERE `status` = '0'");

		foreach ($query->rows as $result) {
			$unsubscribed[oc_strtolower($result['email'])] = true;
		}

		$unique = [];

		foreach ($recipients as $recipient) {
			$email = oc_strtolower(trim((string)$recipient['email']));

			if (!filter_var($email, FILTER_VALIDATE_EMAIL) || isset($unsubscribed[$email]) || isset($unique[$email])) {
				continue;
			}

			$unique[$email] = [
				'email' => $email,
				'name'  => trim((string)($recipient['name'] ?? ''))
			];
		}

		return array_values($unique);
	}

	/**
	 * Get Queue Pending Total
	 *
	 * @param int $campaign_id
	 * @return int
	 */
	public function getQueuePendingTotal(int $campaign_id): int {
		$query = $this->db->query("SELECT COUNT(*) AS `total` FROM `" . DB_PREFIX . "newsletter_queue` WHERE `campaign_id` = '" . (int)$campaign_id . "' AND `status` = '0'");

		return (int)$query->row['total'];
	}

	/**
	 * Create Queue
	 *
	 * Replaces any finished queue for the campaign with a fresh recipient list.
	 *
	 * @param int $campaign_id
	 * @param array $recipients
	 * @return void
	 */
	public function createQueue(int $campaign_id, array $recipients): void {
		$this->db->query("DELETE FROM `" . DB_PREFIX . "newsletter_queue` WHERE `campaign_id` = '" . (int)$campaign_id . "'");

		foreach (array_chunk($recipients, 200) as $chunk) {
			$values = [];

			foreach ($chunk as $recipient) {
				$values[] = "('" . (int)$campaign_id . "', '" . $this->db->escape($recipient['email']) . "', '" . $this->db->escape(oc_substr($recipient['name'], 0, 128)) . "', '0')";
			}

			$this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "newsletter_queue` (`campaign_id`, `email`, `name`, `status`) VALUES " . implode(',', $values));
		}
	}

	/**
	 * Get Queue Batch
	 *
	 * @param int $campaign_id
	 * @param int $limit
	 * @return array
	 */
	public function getQueueBatch(int $campaign_id, int $limit): array {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "newsletter_queue` WHERE `campaign_id` = '" . (int)$campaign_id . "' AND `status` = '0' ORDER BY `queue_id` ASC LIMIT " . (int)$limit);

		return $query->rows;
	}

	/**
	 * Set Queue Status
	 *
	 * @param int $queue_id
	 * @param int $status 1 sent, 2 failed
	 * @return void
	 */
	public function setQueueStatus(int $queue_id, int $status): void {
		$this->db->query("UPDATE `" . DB_PREFIX . "newsletter_queue` SET `status` = '" . (int)$status . "', `date_sent` = NOW() WHERE `queue_id` = '" . (int)$queue_id . "'");
	}

	/**
	 * Get Queue Totals
	 *
	 * @param int $campaign_id
	 * @return array
	 */
	public function getQueueTotals(int $campaign_id): array {
		$query = $this->db->query("SELECT COUNT(*) AS `total`, SUM(`status` = '1') AS `sent`, SUM(`status` = '2') AS `failed` FROM `" . DB_PREFIX . "newsletter_queue` WHERE `campaign_id` = '" . (int)$campaign_id . "'");

		return [
			'total'  => (int)$query->row['total'],
			'sent'   => (int)$query->row['sent'],
			'failed' => (int)$query->row['failed']
		];
	}

	/**
	 * Delete Queue
	 *
	 * @param int $campaign_id
	 * @return void
	 */
	public function deleteQueue(int $campaign_id): void {
		$this->db->query("DELETE FROM `" . DB_PREFIX . "newsletter_queue` WHERE `campaign_id` = '" . (int)$campaign_id . "'");
	}

	/**
	 * Get Unsubscribe Link
	 *
	 * @param string $email
	 * @return string
	 */
	public function getUnsubscribeLink(string $email): string {
		$email = oc_strtolower($email);

		return HTTP_CATALOG . 'index.php?route=marketing/newsletter.unsubscribe&email=' . urlencode($email) . '&code=' . hash_hmac('sha256', $email, $this->getSecret());
	}

	/**
	 * Get Secret
	 *
	 * Signing key for unsubscribe links, created on first use.
	 *
	 * @return string
	 */
	public function getSecret(): string {
		$query = $this->db->query("SELECT `value` FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = 'newsletter' AND `key` = 'newsletter_secret'");

		if ($query->num_rows && $query->row['value']) {
			return $query->row['value'];
		}

		$secret = bin2hex(random_bytes(32));

		$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'newsletter', `key` = 'newsletter_secret', `value` = '" . $this->db->escape($secret) . "', `serialized` = '0'");

		return $secret;
	}

	/**
	 * Install Sync
	 *
	 * Registers the storefront events that keep oc_newsletter_subscriber in step with
	 * the Journal 3 signup form and customer opt-ins, then imports existing opt-ins.
	 * Safe to run repeatedly.
	 *
	 * @return void
	 */
	public function installSync(): void {
		$this->getSecret();

		$this->db->query("DELETE FROM `" . DB_PREFIX . "event` WHERE `code` = 'newsletter_sync'");

		$events = [
			['Newsletter: Journal 3 signup',        'catalog/model/journal3/newsletter.subscribe/after',   'event/newsletter.journal3Subscribe'],
			['Newsletter: Journal 3 unsubscribe',   'catalog/model/journal3/newsletter.unsubscribe/after', 'event/newsletter.journal3Unsubscribe'],
			['Newsletter: customer registration',   'catalog/model/account/customer.addCustomer/after',    'event/newsletter.addCustomer'],
			['Newsletter: customer opt-in changed', 'catalog/model/account/customer.editNewsletter/after', 'event/newsletter.editNewsletter']
		];

		foreach ($events as $event) {
			$this->db->query("INSERT INTO `" . DB_PREFIX . "event` SET `code` = 'newsletter_sync', `description` = '" . $this->db->escape($event[0]) . "', `trigger` = '" . $this->db->escape($event[1]) . "', `action` = '" . $this->db->escape($event[2]) . "', `status` = '1', `sort_order` = '0'");
		}

		// Import opted-in customers and Journal 3 signups. INSERT IGNORE leaves anyone who already unsubscribed alone.
		$this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "newsletter_subscriber` (`email`, `name`, `status`, `date_added`, `date_modified`) SELECT LOWER(`email`), LEFT(CONCAT(`firstname`, ' ', `lastname`), 64), '1', `date_added`, NOW() FROM `" . DB_PREFIX . "customer` WHERE `newsletter` = '1' AND `email` != ''");

		$journal3 = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . 'journal3_newsletter') . "'");

		if ($journal3->num_rows) {
			$this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "newsletter_subscriber` (`email`, `name`, `status`, `date_added`, `date_modified`) SELECT LOWER(`email`), LEFT(`name`, 64), '1', NOW(), NOW() FROM `" . DB_PREFIX . "journal3_newsletter` WHERE `email` != ''");
		}
	}
}

