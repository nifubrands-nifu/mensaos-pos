<?php

namespace App\Support;

/**
 * Catalogue of audit event names. Appendix B of the Order Guide lists the
 * minimum events; the rest are the ones the POS already writes. Use these
 * constants instead of string literals so the names stay greppable.
 */
final class AuditEvents
{
    // Orders (implemented)
    public const ORDER_OPENED = 'order_opened';
    public const ORDER_CLOSED = 'order_closed';
    public const TAB_CREATED = 'tab_created';

    // Appendix B (written by later phases)
    public const ORDER_TRANSFERRED = 'order_transferred';
    public const ORDERS_MERGED = 'orders_merged';
    public const ITEM_DELETED_POST_PRINT = 'item_deleted_post_print';
    public const GUEST_COUNT_CHANGED = 'guest_count_changed';
    public const DISCOUNT_APPLIED = 'discount_applied';
    public const DISCOUNT_REMOVED = 'discount_removed';
    public const GUEST_BILL_PRINTED = 'guest_bill_printed';
    public const GUEST_BILL_VOIDED = 'guest_bill_voided';
    public const PRICE_LIST_CHANGED_OFF_SCHEDULE = 'price_list_changed_off_schedule';
    public const WEIGHT_ADJUSTED_POST_COOK = 'weight_adjusted_post_cook';
    public const COURSE_FIRED = 'course_fired';
    public const ITEM_SPLIT = 'item_split';
    public const ITEMS_MOVED = 'items_moved';
    public const GUEST_ADDED = 'guest_added';
    public const GUEST_DELETED = 'guest_deleted';
    public const ORDER_CONVERTED = 'order_converted';
    public const TABLES_CHANGED = 'order_tables_changed';

    // Attendance and POS sessions (Phase 1)
    public const ATTENDANCE_CLOCK_IN = 'attendance_clock_in';
    public const ATTENDANCE_CLOCK_OUT = 'attendance_clock_out';
    public const ATTENDANCE_PIN_REJECTED = 'attendance_pin_rejected';
    public const POS_SESSION_STARTED = 'pos_session_started';
    public const POS_SESSION_ENDED = 'pos_session_ended';
    public const POS_ACCESS_DENIED = 'pos_access_denied';

    // Authorisation (Phase 2)
    public const PERMISSION_DENIED = 'permission_denied';

    // Catalog (Phase 3)
    public const OOS_SET = 'oos_set';
    public const OOS_CLEARED = 'oos_cleared';
    public const CATALOG_IMPORTED = 'catalog_imported';

    // Order core (Phase 4)
    public const KITCHEN_FIRED = 'kitchen_fired';
    public const ORDER_HELD = 'order_held';
    public const ORDER_RESUMED = 'order_resumed';
    public const ORDER_PRIORITY_CHANGED = 'order_priority_changed';
    public const ORDER_CLOSED_UNPAID = 'order_closed_unpaid';
    public const ORDER_VOIDED = 'order_voided';
    public const ORDER_CLOSED_DELETED = 'order_closed_deleted';
    public const ORDER_RETURNED = 'order_returned';
    public const ITEM_DELETED = 'item_deleted';

    // Discounts and pricing (Phase 7)
    public const CUSTOMER_CREATED = 'customer_created';
    public const CUSTOMER_BOUND = 'customer_bound';
    public const CUSTOMER_UNBOUND = 'customer_unbound';
    public const SERVICE_CHARGE_CHANGED = 'service_charge_changed';

    // Payments and plugins (Phase 8)
    public const PAYMENT_STARTED = 'payment_started';
    public const PAYMENT_SUCCEEDED = 'payment_succeeded';
    public const PAYMENT_FAILED = 'payment_failed';
    public const PAYMENT_CANCELLED = 'payment_cancelled';
    public const PAYMENT_LATE_SUCCESS = 'payment_late_success';
    public const PLUGIN_INSTALLED = 'plugin_installed';
    public const PLUGIN_ENABLED = 'plugin_enabled';
    public const PLUGIN_DISABLED = 'plugin_disabled';
    public const PLUGIN_CONFIGURED = 'plugin_configured';

    // Till and refunds (Phase 8b)
    public const CASH_DEPOSIT = 'cash_deposit';
    public const CASH_WITHDRAWAL = 'cash_withdrawal';
    public const CASH_NO_SALE = 'cash_no_sale';
    public const TILL_CLOSED = 'till_closed';
    public const TILL_HANDOVER = 'till_handover';
    public const TILL_OPENED = 'till_opened';
    public const TILL_CASHIER_SET = 'till_cashier_set';
    public const TILL_COUNT = 'till_count_entered';
    public const TILL_SHORTAGE = 'till_shortage_charged';
    public const TILL_SURPLUS = 'till_surplus_held';
    public const ORDER_CARRIED = 'order_carried_to_next_shift';
    public const HOUSE_CHARGED = 'house_account_charged';
    public const HOUSE_REPAID = 'house_account_repaid';
    public const HOUSE_ACCOUNT_SAVED = 'house_account_saved';
    public const REFUND_ISSUED = 'refund_issued';
    public const REFUND_FAILED = 'refund_failed';

    public const NOTICE_SAVED = 'notice_saved';
    public const NOTICE_REMOVED = 'notice_removed';

    // Service modules (Phase 9b)
    public const RESERVATION_CREATED = 'reservation_created';
    public const RESERVATION_CHANGED = 'reservation_changed';
    public const RESERVATION_CANCELED = 'reservation_canceled';
    public const RESERVATION_SEATED = 'reservation_seated';
    public const RESERVATION_ARRIVED = 'reservation_arrived';
    public const RESERVATION_NO_SHOW = 'reservation_no_show';
    public const WAITLIST_CHANGED = 'waitlist_changed';
    public const FLOOR_LAYOUT_CHANGED = 'floor_layout_changed';
    public const TABLE_ASSIGNMENT_CHANGED = 'table_assignment_changed';
    public const DEPOSIT_TAKEN = 'deposit_taken';
    public const DEPOSIT_APPLIED = 'deposit_applied';
    public const DEPOSIT_REFUNDED = 'deposit_refunded';
    public const CREDIT_REQUESTED = 'credit_requested';
    public const CREDIT_APPROVED = 'credit_approved';
    public const CREDIT_SUSPENDED = 'credit_suspended';
    public const CREDIT_CHARGED = 'credit_charged';
    public const CREDIT_PAYMENT = 'credit_payment_received';
    public const DELIVERY_STATUS = 'delivery_status_changed';
    public const COMPANY_SAVED = 'company_saved';
    public const CUSTOMER_SAVED = 'customer_saved';
    public const BARCODE_SET = 'barcode_set';
    public const BARCODE_LABELS = 'barcode_labels_requested';

    // Kitchen display (Phase 9)
    public const KITCHEN_ITEM_STATUS = 'kitchen_item_status';
    public const KITCHEN_TICKET_BUMPED = 'kitchen_ticket_bumped';
    public const KITCHEN_TICKET_RECALLED = 'kitchen_ticket_recalled';

    // Tools and devices (Phase 10)
    public const DEVICE_SAVED = 'device_saved';
    public const DEVICE_REMOVED = 'device_removed';
    public const DEVICE_ASSIGNED = 'device_assigned';
    public const DEVICE_TESTED = 'device_tested';
    public const SYNC_FORCED = 'sync_forced';
    public const DEVICE_IDENTIFIED = 'device_identified';
    public const DEVICE_DRAWER_OPENED = 'device_drawer_opened';
    public const PRINT_RETRIED = 'print_job_retried';
    public const PRINT_FAILED = 'print_job_failed';
    public const PRINT_TEMPLATE_SAVED = 'print_template_saved';
    public const RECEIPT_EMAILED = 'receipt_emailed';
    public const PRINT_BACKUP_USED = 'print_backup_used';
    public const FISCAL_SUBMITTED = 'fiscal_submitted';
    public const FISCAL_FAILED = 'fiscal_failed';
    public const STAFF_DEVICE_ID_SET = 'staff_device_id_set';
}
