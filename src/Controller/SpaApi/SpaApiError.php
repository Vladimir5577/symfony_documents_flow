<?php

declare(strict_types=1);

namespace App\Controller\SpaApi;

final class SpaApiError
{
    public const ACCESS_DENIED = 'access_denied';
    public const ATTACHMENT_NOT_FOUND = 'attachment_not_found';
    public const COMMENT_AUTHOR_ONLY = 'comment_author_only';
    public const COMMENT_BODY_REQUIRED = 'comment_body_required';
    public const COMMENT_BODY_TOO_LONG = 'comment_body_too_long';
    public const COMMENT_FILE_NOT_FOUND = 'comment_file_not_found';
    public const COMMENT_NOT_FOUND = 'comment_not_found';
    public const COMMENT_VALIDATION_FAILED = 'comment_validation_failed';
    public const FILE_NOT_FOUND_ON_DISK = 'file_not_found_on_disk';
    public const FILE_NOT_PROVIDED = 'file_not_provided';
    public const INVALID_CREDENTIALS = 'invalid_credentials';
    public const INVALID_JSON = 'invalid_json';
    public const ORGANIZATION_NOT_FOUND = 'organization_not_found';
    /** Единственная ошибка SPA API с ответом 429: сработал login_throttling. */
    public const TOO_MANY_LOGIN_ATTEMPTS = 'too_many_login_attempts';
    public const UPDATE_FIELDS_REQUIRED = 'update_fields_required';
    public const USER_NOT_FOUND = 'user_not_found';
    public const DOCUMENT_NOT_FOUND = 'document_not_found';
    public const DOCUMENT_TYPE_NOT_FOUND = 'document_type_not_found';
    public const DOCUMENT_NAME_REQUIRED = 'document_name_required';
    public const DOCUMENT_INVALID_STATUS = 'document_invalid_status';
    public const DOCUMENT_INVALID_DEADLINE = 'document_invalid_deadline';
    public const DOCUMENT_CANNOT_PUBLISH_DRAFT = 'document_cannot_publish_draft';
    public const DOCUMENT_NO_RECIPIENTS = 'document_no_recipients';
    public const DOCUMENT_VALIDATION_FAILED = 'document_validation_failed';
    /** Файл для редактора — только у черновика, который можно править. */
    public const DOCUMENT_OFFICE_DRAFT_ONLY = 'document_office_draft_only';
    /** Файл не docx, не xlsx, не pptx и не pdf. */
    public const DOCUMENT_FILE_NOT_DOCX = 'document_file_not_docx';
    /** Пустое имя, служебные символы, чужое расширение или длина больше колонки. */
    public const DOCUMENT_FILE_NAME_INVALID = 'document_file_name_invalid';
    public const DOCUMENT_FILE_EDITOR_FAILED = 'document_file_editor_failed';
    public const DOCUMENT_FILE_CONVERSION_FAILED = 'document_file_conversion_failed';
    public const DOCUMENT_FILE_NOT_PDF = 'document_file_not_pdf';
    public const DOCUMENT_FILE_SIGN_FAILED = 'document_file_sign_failed';
    public const DOCUMENT_SIGNATURE_INVALID = 'document_signature_invalid';
    public const DOCUMENT_SIGN_PASSWORD_INVALID = 'document_sign_password_invalid';
    public const ORGANIZATION_REQUIRED = 'organization_required';
    public const POST_NOT_FOUND = 'post_not_found';
    public const POST_TITLE_REQUIRED = 'post_title_required';
    public const POST_TYPE_REQUIRED = 'post_type_required';
    public const POST_INVALID_TYPE = 'post_invalid_type';
    public const POST_COVER_INVALID_IMAGE = 'post_cover_invalid_image';
    public const POST_COVER_TOO_LARGE = 'post_cover_too_large';
    public const POST_FILE_TOO_LARGE = 'post_file_too_large';
    public const POST_FILE_UPLOAD_ERROR = 'post_file_upload_error';
    public const POST_COMMENT_EMPTY = 'post_comment_empty';
    public const POST_FILE_NOT_FOUND = 'post_file_not_found';
    public const POST_FILE_NOT_FOUND_ON_DISK = 'post_file_not_found_on_disk';
    public const INVENTORY_ACCESS_EXISTS = 'inventory_access_exists';
    public const INVENTORY_ACCESS_NOT_FOUND = 'inventory_access_not_found';
    public const INVENTORY_CATEGORY_HAS_ITEMS = 'inventory_category_has_items';
    public const INVENTORY_CATEGORY_NAME_EXISTS = 'inventory_category_name_exists';
    public const INVENTORY_CATEGORY_NAME_REQUIRED = 'inventory_category_name_required';
    public const INVENTORY_CATEGORY_NOT_ALLOWED = 'inventory_category_not_allowed';
    public const INVENTORY_CATEGORY_NOT_FOUND = 'inventory_category_not_found';
    /** Родителем выбрана сама категория или её потомок — получился бы цикл. */
    public const INVENTORY_CATEGORY_PARENT_INVALID = 'inventory_category_parent_invalid';
    /** Вложенность превысила CategoryTree::MAX_DEPTH. */
    public const INVENTORY_CATEGORY_TOO_DEEP = 'inventory_category_too_deep';
    public const INVENTORY_EXPORT_TOO_LARGE = 'inventory_export_too_large';
    public const INVENTORY_FILE_NOT_FOUND = 'inventory_file_not_found';
    public const INVENTORY_FILE_TOO_LARGE = 'inventory_file_too_large';
    public const INVENTORY_FILE_TYPE_NOT_ALLOWED = 'inventory_file_type_not_allowed';
    public const INVENTORY_FILE_UPLOAD_FAILED = 'inventory_file_upload_failed';
    public const INVENTORY_INVALID_DATE = 'inventory_invalid_date';
    public const INVENTORY_INVALID_PRICE = 'inventory_invalid_price';
    public const INVENTORY_INVALID_QUANTITY = 'inventory_invalid_quantity';
    public const INVENTORY_INVALID_STATUS = 'inventory_invalid_status';
    public const INVENTORY_ITEM_NOT_FOUND = 'inventory_item_not_found';
    public const INVENTORY_ITEM_NUMBER_EXISTS = 'inventory_item_number_exists';
    public const INVENTORY_NO_ACCESS = 'inventory_no_access';
    public const INVENTORY_NOMENCLATURE_HAS_ITEMS = 'inventory_nomenclature_has_items';
    public const INVENTORY_NOMENCLATURE_NAME_EXISTS = 'inventory_nomenclature_name_exists';
    public const INVENTORY_NOMENCLATURE_NAME_REQUIRED = 'inventory_nomenclature_name_required';
    public const INVENTORY_NOMENCLATURE_NOT_FOUND = 'inventory_nomenclature_not_found';
    public const INVENTORY_NOMENCLATURE_REQUIRED = 'inventory_nomenclature_required';
    public const INVENTORY_ORGANIZATION_NOT_ALLOWED = 'inventory_organization_not_allowed';
    public const INVENTORY_UPD_HAS_ITEMS = 'inventory_upd_has_items';
    public const INVENTORY_UPD_NOT_FOUND = 'inventory_upd_not_found';
    public const INVENTORY_UPD_ORGANIZATION_MISMATCH = 'inventory_upd_organization_mismatch';
    public const INVENTORY_UPD_NUMBER_REQUIRED = 'inventory_upd_number_required';
    public const INVENTORY_USER_NOT_IN_ORGANIZATION = 'inventory_user_not_in_organization';

    // Документы к ознакомлению
    public const ACK_CATEGORY_HAS_DOCUMENTS = 'ack_category_has_documents';
    public const ACK_CATEGORY_NAME_REQUIRED = 'ack_category_name_required';
    public const ACK_CATEGORY_NAME_TAKEN = 'ack_category_name_taken';
    public const ACK_CATEGORY_NOT_FOUND = 'ack_category_not_found';
    public const ACK_DOCUMENT_ALREADY_PUBLISHED = 'ack_document_already_published';
    public const ACK_DOCUMENT_AUDIENCE_INVALID = 'ack_document_audience_invalid';
    public const ACK_DOCUMENT_DEADLINE_INVALID = 'ack_document_deadline_invalid';
    /** Действие требует опубликованного и неархивного документа. */
    public const ACK_DOCUMENT_NOT_ACTIVE = 'ack_document_not_active';
    public const ACK_DOCUMENT_NOT_FOUND = 'ack_document_not_found';
    public const ACK_DOCUMENT_NO_FILES = 'ack_document_no_files';
    public const ACK_DOCUMENT_NO_RECIPIENTS = 'ack_document_no_recipients';
    public const ACK_DOCUMENT_TITLE_REQUIRED = 'ack_document_title_required';
    public const ACK_FILE_NOT_FOUND = 'ack_file_not_found';
    public const ACK_FILE_TOO_LARGE = 'ack_file_too_large';
    public const ACK_FILE_TYPE_NOT_ALLOWED = 'ack_file_type_not_allowed';
    /** Ознакомление уже отмечено: назад его не отыгрывают. */
    public const ACK_STATUS_ALREADY_FINAL = 'ack_status_already_final';
    public const ACK_STATUS_COMMENT_REQUIRED = 'ack_status_comment_required';
    public const ACK_STATUS_INVALID = 'ack_status_invalid';

    public const FILE_GROUP_NOT_FOUND = 'file_group_not_found';
    public const FILE_GROUP_NAME_REQUIRED = 'file_group_name_required';
    public const FILE_GROUP_FOLDER_NOT_FOUND = 'file_group_folder_not_found';
    public const FILE_GROUP_FOLDER_EXISTS = 'file_group_folder_exists';
    public const FILE_GROUP_FILE_NOT_FOUND = 'file_group_file_not_found';
    public const FILE_GROUP_FILE_NAME_INVALID = 'file_group_file_name_invalid';
    public const FILE_GROUP_FILE_TYPE = 'file_group_file_type';
    public const FILE_GROUP_FILE_TOO_LARGE = 'file_group_file_too_large';
    public const FILE_GROUP_EXCALIDRAW_INVALID = 'file_group_excalidraw_invalid';
    public const FILE_GROUP_MEMBER_NOT_FOUND = 'file_group_member_not_found';
    public const FILE_GROUP_OWNER_NOT_MEMBER = 'file_group_owner_not_member';
    public const FILE_GROUP_EDITOR_FAILED = 'file_group_editor_failed';
    /** Папку тащат внутрь её же подпапки — дерево замкнулось бы в кольцо. */
    public const FILE_GROUP_FOLDER_LOOP = 'file_group_folder_loop';

    // Отчёты аналитики
    public const ANALYTICS_REPORT_NOT_FOUND = 'analytics_report_not_found';
    public const ANALYTICS_REPORT_BOARD_NOT_AVAILABLE = 'analytics_report_board_not_available';
    public const ANALYTICS_REPORT_EMPTY_PAYLOAD = 'analytics_report_empty_payload';
    public const ANALYTICS_REPORT_INVALID_NUMBER = 'analytics_report_invalid_number';
    public const ANALYTICS_REPORT_EDIT_FORBIDDEN = 'analytics_report_edit_forbidden';
    public const ANALYTICS_REPORT_CONFIRM_FORBIDDEN = 'analytics_report_confirm_forbidden';
    public const ANALYTICS_REPORT_DELETE_FORBIDDEN = 'analytics_report_delete_forbidden';
    public const ANALYTICS_REPORT_PERIOD_CHANGE_FORBIDDEN = 'analytics_report_period_change_forbidden';
    public const ANALYTICS_REPORT_PERIOD_REQUIRED = 'analytics_report_period_required';
    public const ANALYTICS_REPORT_PERIOD_SAME = 'analytics_report_period_same';
    public const ANALYTICS_REPORT_PERIOD_NOT_FOUND = 'analytics_report_period_not_found';
    public const ANALYTICS_REPORT_PERIOD_TYPE_MISMATCH = 'analytics_report_period_type_mismatch';
    public const ANALYTICS_REPORT_PERIOD_DUPLICATE = 'analytics_report_period_duplicate';

    // Настройки аналитики (админка)
    public const ANALYTICS_METRIC_NOT_FOUND = 'analytics_metric_not_found';
    public const ANALYTICS_METRIC_BUSINESS_KEY_REQUIRED = 'analytics_metric_business_key_required';
    public const ANALYTICS_METRIC_NAME_REQUIRED = 'analytics_metric_name_required';
    public const ANALYTICS_METRIC_TYPE_INVALID = 'analytics_metric_type_invalid';
    public const ANALYTICS_METRIC_UNIT_REQUIRED = 'analytics_metric_unit_required';
    public const ANALYTICS_METRIC_AGGREGATION_INVALID = 'analytics_metric_aggregation_invalid';
    public const ANALYTICS_METRIC_INPUT_TYPE_INVALID = 'analytics_metric_input_type_invalid';
    public const ANALYTICS_METRIC_CATEGORY_INVALID = 'analytics_metric_category_invalid';
    public const ANALYTICS_METRIC_BUSINESS_KEY_TAKEN = 'analytics_metric_business_key_taken';
    public const ANALYTICS_METRIC_IN_USE = 'analytics_metric_in_use';

    public const ANALYTICS_BOARD_NOT_FOUND = 'analytics_board_not_found';
    public const ANALYTICS_BOARD_NAME_REQUIRED = 'analytics_board_name_required';
    public const ANALYTICS_BOARD_NAME_TAKEN = 'analytics_board_name_taken';
    public const ANALYTICS_BOARD_CATEGORY_INVALID = 'analytics_board_category_invalid';
    public const ANALYTICS_BOARD_CATEGORY_LOCKED = 'analytics_board_category_locked';
    public const ANALYTICS_BOARD_PERIOD_TYPE_INVALID = 'analytics_board_period_type_invalid';
    public const ANALYTICS_BOARD_PERIOD_TYPE_LOCKED = 'analytics_board_period_type_locked';
    public const ANALYTICS_BOARD_ROLE_NOT_FOUND = 'analytics_board_role_not_found';
    public const ANALYTICS_BOARD_IN_USE = 'analytics_board_in_use';
    public const ANALYTICS_BOARD_VERSION_NOT_FOUND = 'analytics_board_version_not_found';
    public const ANALYTICS_BOARD_VERSION_ACTIVE_DELETE_FORBIDDEN = 'analytics_board_version_active_delete_forbidden';
    public const ANALYTICS_BOARD_VERSION_HAS_REPORTS = 'analytics_board_version_has_reports';
    public const ANALYTICS_BOARD_VERSION_METRICS_INVALID = 'analytics_board_version_metrics_invalid';
}
