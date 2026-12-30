<?php

declare(strict_types=1);

namespace SCM\Http\Api;

use SCM\Http\Controller\CampaignApiController;
use SCM\Http\Controller\CommercialCallsApiController;
use SCM\Http\Controller\CommercialMandatesApiController;
use SCM\Http\Controller\CommercialPphApiController;
use SCM\Http\Controller\CommercialProfileApiController;
use SCM\Http\Controller\CommercialQuotesApiController;
use SCM\Http\Controller\CommercialStudiesApiController;
use SCM\Http\Controller\CommercialApiController;
use SCM\Http\Controller\CommercialReportsApiController;
use SCM\Http\Controller\PromotionApiController;
use SCM\Http\Controller\StrategicPlanApiController;

final class CommercialActionRouter
{
  /** Endpoints de la pestaña Promoción: los atiende PromotionApiController, que se crea solo cuando se piden. */
  public const PROMOTION_ACTIONS = [
    'commercial_promo_analytics_logs' => 'analyticsLogs',
    'commercial_pop_product_save' => 'popProductSave',
    'commercial_pop_stock_adjust' => 'popStockAdjust',
    'commercial_pop_product_active' => 'popProductActive',
    'commercial_pop_delivery_create' => 'popDeliveryCreate',
    'commercial_pop_delivery_cancel' => 'popDeliveryCancel',
    'commercial_pop_sync' => 'popSync',
    'commercial_social_sync' => 'socialSync',
    'commercial_social_disconnect' => 'socialDisconnect',
    'commercial_piece_save' => 'pieceSave',
    'commercial_piece_active' => 'pieceActive',
    'commercial_piece_posts' => 'piecePosts',
    'commercial_piece_links' => 'pieceLinks',
    'commercial_staff_card_save' => 'staffCardSave',
    'commercial_staff_card_remove' => 'staffCardRemove',
    'commercial_attribution_campaign' => 'attributionCampaign',
    'commercial_attribution_piece' => 'attributionPiece',
    'commercial_attribution_cost' => 'attributionCost',
    'commercial_attribution_cost_void' => 'attributionCostVoid',
    'commercial_attribution_import' => 'attributionImport',
    'commercial_attribution_results' => 'attributionResults',
    'commercial_segment_form' => 'segmentForm',
    'commercial_segment_preview' => 'segmentPreview',
    'commercial_segment_save' => 'segmentSave',
    'commercial_segment_state' => 'segmentState',
    'commercial_segment_query' => 'segmentQuery',
  ];

  /** Endpoints de Herramientas › Plan estratégico: los atiende StrategicPlanApiController, creado solo cuando se piden. */
  public const STRATEGY_ACTIONS = [
    'commercial_plan_list' => 'list',
    'commercial_plan_save' => 'save',
    'commercial_plan_delete' => 'delete',
    'commercial_plan_progress' => 'progress',
    'commercial_plan_result' => 'result',
    'commercial_plan_status' => 'status',
    'commercial_plan_copy' => 'copy',
    'commercial_plan_budget_activities' => 'budgetActivities',
    'commercial_plan_budget_sync' => 'budgetSync',
    'commercial_plan_budget_people' => 'budgetPeople',
  ];

  /** Endpoints de Notificaciones › Campañas y Plantillas de correo: los atiende CampaignApiController. */
  public const CAMPAIGN_ACTIONS = [
    'commercial_campaign_preview' => 'preview',
    'commercial_campaign_rne_open' => 'rneOpen',
    'commercial_campaign_rne_close' => 'rneClose',
    'commercial_campaign_send' => 'send',
    'commercial_campaign_test' => 'test',
    'commercial_campaign_report' => 'report',
    'commercial_campaign_detail' => 'detail',
    'commercial_campaign_control' => 'control',
    'commercial_template_get' => 'templateGet',
    'commercial_template_save' => 'templateSave',
  ];

  /** Pestaña Reportes comerciales: los atiende CommercialReportsApiController. */
  public const REPORT_ACTIONS = [
    'commercial_reports_own' => 'own',
    'commercial_reports_account_create' => 'accountCreate',
    'commercial_reports_consolidated' => 'consolidated',
    'commercial_reports_pay_reports' => 'payReports',
    'commercial_reports_pay_all' => 'payAll',
    'commercial_rent_commission_charge' => 'rentCharge',
    'commercial_rent_commissions' => 'rentList',
    'commercial_rent_commission_mark' => 'rentMark',
    'commercial_rent_commission_unmark' => 'rentUnmark',
    'commercial_budget_results' => 'budgetResults',
    'commercial_budget_results_detail' => 'budgetResultsDetail',
    'commercial_youtube_videos_report' => 'youtubeVideos',
    'commercial_reasons_report' => 'reasonsReport',
    'commercial_reports_value' => 'value',
    'commercial_reports_manual_options' => 'manualOptions',
    'commercial_reports_manual_create' => 'manualCreate',
    'commercial_reports_accounts' => 'accounts',
    'commercial_reports_pay_accounts' => 'payAccounts',
    'commercial_reports_account' => 'account',
    'commercial_reports_account_pdf' => 'accountPdf',
    'commercial_reports_account_excel' => 'accountExcel',
    'commercial_sign_reports_own' => 'signsOwn',
    'commercial_sign_reports_account_create' => 'signsAccountCreate',
    'commercial_sign_reports_accounts' => 'signsAccounts',
    'commercial_sign_reports_pay_accounts' => 'signsPayAccounts',
    'commercial_sign_reports_account' => 'signsAccount',
    'commercial_sign_reports_account_pdf' => 'signsAccountPdf',
    'commercial_sign_reports_account_excel' => 'signsAccountExcel',
    'commercial_sign_reports_team' => 'signsTeam',
    'commercial_sign_reports_pay' => 'signsPay',
    'commercial_sign_reports_evidence' => 'signsEvidence',
    'commercial_sign_reports_delete' => 'signsDelete',
  ];

  /** Actividades comerciales › Llamadas: los atiende CommercialCallsApiController. */
  public const CALL_ACTIONS = [
    'commercial_calls_list' => 'list',
    'commercial_calls_form' => 'form',
    'commercial_calls_save' => 'save',
    'commercial_calls_delete' => 'delete',
    'commercial_calls_task_form' => 'taskForm',
    'commercial_calls_task_save' => 'taskSave',
    'commercial_calls_history' => 'history',
    'commercial_calls_card' => 'card',
    'commercial_calls_property' => 'property',
    'commercial_calls_sign' => 'sign',
    'commercial_calls_discard' => 'discard',
    'commercial_calls_discard_act' => 'discardAct',
    'commercial_calls_smart_fill' => 'smartFill',
  ];

  /** Cotizaciones de inmuebles (popup de la tarea y Actividades comerciales › Cotizaciones): CommercialQuotesApiController. */
  public const QUOTE_ACTIONS = [
    'commercial_quote_form' => 'form',
    'commercial_quote_properties' => 'properties',
    'commercial_quote_create' => 'create',
    'commercial_quotes_list' => 'list',
    'commercial_quote_view' => 'view',
    'commercial_quote_similar' => 'similar',
    'commercial_quote_authorizations' => 'authorizations',
    'commercial_quote_authorize' => 'authorize',
  ];

  /** Estudios de aseguradora (popup de la tarea y Actividades comerciales › Estudios): CommercialStudiesApiController. */
  public const STUDY_ACTIONS = [
    'commercial_study_form' => 'form',
    'commercial_study_create' => 'create',
    'commercial_study_update' => 'update',
    'commercial_study_respond' => 'respond',
    'commercial_study_properties' => 'properties',
    'commercial_study_desist' => 'desist',
    'commercial_study_desist_form' => 'desistForm',
    'commercial_study_respond_form' => 'respondForm',
    'commercial_studies_list' => 'list',
    'commercial_study_view' => 'view',
  ];

  /** Contratos de mandato (Actividades comerciales › Mandatos): CommercialMandatesApiController. */
  public const MANDATE_ACTIONS = [
    'commercial_mandates_list' => 'list',
    'commercial_mandate_view' => 'view',
    'commercial_mandate_task' => 'task',
    'commercial_mandate_form' => 'form',
    'commercial_mandate_save' => 'save',
    'commercial_mandate_sign' => 'sign',
    'commercial_mandate_send_owner' => 'sendOwner',
    'commercial_mandate_mark_leased' => 'markLeased',
    'commercial_mandate_search' => 'search',
    'commercial_mandate_property' => 'property',
    'commercial_closing_sheets_list' => 'closingList',
  ];

  /** Club PPH (Registrar y Registros › Club PPH, Mis Club PPH): CommercialPphApiController. */
  public const PPH_ACTIONS = [
    'commercial_pph_list' => 'list',
    'commercial_pph_form' => 'form',
    'commercial_pph_save' => 'save',
    'commercial_pph_phone' => 'phone',
    'commercial_pph_fund' => 'fund',
    'commercial_pph_buildings_save' => 'buildingsSave',
    'commercial_pph_pilot_list' => 'pilotList',
    'commercial_pph_pilot_form' => 'pilotForm',
    'commercial_pph_pilot_save' => 'pilotSave',
  ];

  /** Menú del usuario (Mi perfil, Mis políticas, Mis funciones, Mis ejecuciones y presupuestos): CommercialProfileApiController. */
  public const PROFILE_ACTIONS = [
    'commercial_me_profile' => 'profile',
    'commercial_me_policies' => 'policies',
    'commercial_me_policy' => 'policy',
    'commercial_me_policy_confirm' => 'policyConfirm',
    'commercial_me_functions' => 'functions',
    'commercial_me_budget' => 'budget',
    'commercial_me_budget_detail' => 'budgetDetail',
    'commercial_me_score' => 'score',
  ];

  private CommercialApiController $controller;
  /** @var (\Closure():PromotionApiController)|null */
  private ?\Closure $promotion;
  /** @var (\Closure():StrategicPlanApiController)|null */
  private ?\Closure $strategy;
  /** @var (\Closure():CampaignApiController)|null */
  private ?\Closure $campaigns;
  /** @var (\Closure():CommercialReportsApiController)|null */
  private ?\Closure $reports;
  /** @var (\Closure():CommercialCallsApiController)|null */
  private ?\Closure $calls;
  /** @var (\Closure():CommercialQuotesApiController)|null */
  private ?\Closure $quotes;
  /** @var (\Closure():CommercialStudiesApiController)|null */
  private ?\Closure $studies;
  /** @var (\Closure():CommercialMandatesApiController)|null */
  private ?\Closure $mandates;
  /** @var (\Closure():CommercialPphApiController)|null */
  private ?\Closure $pph;
  /** @var (\Closure():CommercialProfileApiController)|null */
  private ?\Closure $profile;

  /**
   * @param (\Closure():PromotionApiController)|null $promotion
   * @param (\Closure():StrategicPlanApiController)|null $strategy
   * @param (\Closure():CampaignApiController)|null $campaigns
   * @param (\Closure():CommercialReportsApiController)|null $reports
   * @param (\Closure():CommercialCallsApiController)|null $calls
   * @param (\Closure():CommercialQuotesApiController)|null $quotes
   * @param (\Closure():CommercialStudiesApiController)|null $studies
   * @param (\Closure():CommercialMandatesApiController)|null $mandates
   * @param (\Closure():CommercialPphApiController)|null $pph
   * @param (\Closure():CommercialProfileApiController)|null $profile
   */
  public function __construct(CommercialApiController $controller, ?\Closure $promotion = null, ?\Closure $strategy = null, ?\Closure $campaigns = null, ?\Closure $reports = null, ?\Closure $calls = null, ?\Closure $quotes = null, ?\Closure $studies = null, ?\Closure $mandates = null, ?\Closure $pph = null, ?\Closure $profile = null)
  {
    $this->pph = $pph;
    $this->profile = $profile;
    $this->controller = $controller;
    $this->promotion = $promotion;
    $this->strategy = $strategy;
    $this->campaigns = $campaigns;
    $this->reports = $reports;
    $this->calls = $calls;
    $this->quotes = $quotes;
    $this->studies = $studies;
    $this->mandates = $mandates;
  }

  /** @param array<string,mixed> $input */
  public function dispatch(string $action, array $input): bool
  {
    if (isset(self::PROMOTION_ACTIONS[$action])) {
      if ($this->promotion === null) {
        return false;
      }
      $target = ($this->promotion)();
      $method = self::PROMOTION_ACTIONS[$action];
    } elseif (isset(self::STRATEGY_ACTIONS[$action])) {
      if ($this->strategy === null) {
        return false;
      }
      $target = ($this->strategy)();
      $method = self::STRATEGY_ACTIONS[$action];
    } elseif (isset(self::CAMPAIGN_ACTIONS[$action])) {
      if ($this->campaigns === null) {
        return false;
      }
      $target = ($this->campaigns)();
      $method = self::CAMPAIGN_ACTIONS[$action];
    } elseif (isset(self::REPORT_ACTIONS[$action])) {
      if ($this->reports === null) {
        return false;
      }
      $target = ($this->reports)();
      $method = self::REPORT_ACTIONS[$action];
    } elseif (isset(self::CALL_ACTIONS[$action])) {
      if ($this->calls === null) {
        return false;
      }
      $target = ($this->calls)();
      $method = self::CALL_ACTIONS[$action];
    } elseif (isset(self::QUOTE_ACTIONS[$action])) {
      if ($this->quotes === null) {
        return false;
      }
      $target = ($this->quotes)();
      $method = self::QUOTE_ACTIONS[$action];
    } elseif (isset(self::STUDY_ACTIONS[$action])) {
      if ($this->studies === null) {
        return false;
      }
      $target = ($this->studies)();
      $method = self::STUDY_ACTIONS[$action];
    } elseif (isset(self::MANDATE_ACTIONS[$action])) {
      if ($this->mandates === null) {
        return false;
      }
      $target = ($this->mandates)();
      $method = self::MANDATE_ACTIONS[$action];
    } elseif (isset(self::PPH_ACTIONS[$action])) {
      if ($this->pph === null) {
        return false;
      }
      $target = ($this->pph)();
      $method = self::PPH_ACTIONS[$action];
    } elseif (isset(self::PROFILE_ACTIONS[$action])) {
      if ($this->profile === null) {
        return false;
      }
      $target = ($this->profile)();
      $method = self::PROFILE_ACTIONS[$action];
    } else {
      $target = $this->controller;
      $method = self::controllerMethod($action);
    }
    if ($method === null) {
      return false;
    }
    $target->{$method}($input);
    return true;
  }

  private static function controllerMethod(string $action): ?string
  {
    return [
      'commercial_tickets_filter' => 'filterTickets',
      'commercial_ticket_detail' => 'ticketDetail',
      'commercial_ticket_deliveries' => 'ticketDeliveries',
      'commercial_ticket_analyze' => 'analyzeTicket',
      'commercial_ticket_analysis_delete' => 'deleteAnalysis',
      'commercial_ticket_status' => 'changeStatus',
      'commercial_ticket_reassign' => 'reassign',
      'commercial_ticket_edit' => 'editTicketData',
      'commercial_ticket_reply' => 'reply',
      'commercial_ticket_note' => 'addNote',
      'commercial_ticket_follow_up' => 'followUp',
      'commercial_ticket_contact' => 'contactLog',
      'commercial_ticket_neighborhoods' => 'neighborhoods',
      'commercial_ticket_offers' => 'purchaseOffers',
      'commercial_ticket_offer_save' => 'purchaseOfferSave',
      'commercial_ticket_origin' => 'taskOrigin',
      'commercial_ticket_origin_save' => 'taskOriginSave',
      'commercial_ticket_referral' => 'taskReferral',
      'commercial_ticket_referral_save' => 'taskReferralSave',
      'commercial_ticket_recovery' => 'taskRecovery',
      'commercial_ticket_recovery_save' => 'taskRecoverySave',
      'commercial_ticket_requirements' => 'clientRequirements',
      'commercial_ticket_requirements_save' => 'clientRequirementsSave',
      'commercial_ticket_neighborhoods_answer' => 'neighborhoodsAnswer',
      'commercial_follow_up_decide' => 'followUpDecide',
      'commercial_follow_up_help' => 'followUpHelp',
      'commercial_quality_review' => 'qualityReview',
      'commercial_ticket_postpone' => 'postpone',
      'commercial_ticket_resume_date' => 'resumeDateSet',
      'commercial_ticket_activate' => 'activate',
      'commercial_ticket_close' => 'close',
      'commercial_ticket_mark_sold' => 'markSold',
      'commercial_captation_handoff' => 'captationHandoff',
      'commercial_captation_link' => 'captationLink',
      'commercial_captation_original' => 'captationOriginal',
      'commercial_captation_dismiss' => 'captationDismiss',
      'commercial_reply_guide_save' => 'replyGuideSave',
      'commercial_reply_guide_delete' => 'replyGuideDelete',
      'commercial_timeline_edit' => 'timelineEdit',
      'commercial_timeline_delete' => 'timelineDelete',
      'commercial_permissions_save' => 'savePermissions',
      'commercial_calendar_due' => 'calendarDue',
      'commercial_calendar_cita_notify' => 'calendarCitaNotify',
      'commercial_settings_load' => 'settingsLoad',
      'commercial_form_draft_load' => 'formDraftLoad',
      'commercial_form_draft_save' => 'formDraftSave',
      'commercial_form_draft_delete' => 'formDraftDelete',
      'commercial_settings_save' => 'settingsSave',
      'commercial_settings_banner' => 'settingsBanner',
      'commercial_settings_hasta_pronto' => 'settingsFarewell',
      'commercial_settings_video_closing' => 'settingsVideoClosing',
      'commercial_notifications_recipients' => 'notificationRecipients',
      'commercial_notifications_send' => 'sendNotifications',
      'commercial_notifications_queue' => 'notificationQueue',
      'commercial_notifications_detail' => 'notificationDetail',
      'commercial_notifications_delete' => 'deleteNotification',
      'commercial_notifications_report' => 'notificationReport',
      'commercial_contact_lookup' => 'contactLookup',
      'commercial_contact_save' => 'contactSave',
      'commercial_contact_lift' => 'contactLift',
      'commercial_contact_list' => 'contactList',
      'commercial_contact_void' => 'contactVoid',
      'commercial_data_request_save' => 'dataRequestSave',
      'commercial_actor_detail' => 'actorDetail',
      'commercial_actor_preview' => 'actorPreview',
      'commercial_actor_save' => 'actorSave',
      'commercial_property_updates' => 'propertyUpdates',
      'commercial_signs_control' => 'signsControl',
      'commercial_sign_lookup' => 'signLookup',
      'commercial_sign_save' => 'signSave',
      'commercial_task_sign_form' => 'taskSignForm',
      'commercial_task_sign_view' => 'taskSignView',
      'commercial_sign_registry_view' => 'signRegistryView',
      'commercial_tools_preapproval_lookup' => 'preapprovalLookup',
      'commercial_tools_preapproval_pdf' => 'preapprovalPdf',
      'commercial_tools_market_options' => 'marketOptions',
      'commercial_tools_market_analyze' => 'marketAnalyze',
      'commercial_tools_cleaning_calculate' => 'cleaningCalculate',
      'commercial_tools_cleaning_pdf' => 'cleaningPdf',
      'commercial_tools_utm_options' => 'utmOptions',
      'commercial_property_entry_form' => 'propertyEntryForm',
      'commercial_property_entry_save' => 'propertyEntrySave',
      'commercial_property_reserve_code' => 'propertyReserveCode',
      'commercial_property_discard_code' => 'propertyDiscardCode',
      'commercial_property_neighborhood' => 'propertyNeighborhood',
      'commercial_property_owner_search' => 'propertyOwnerSearch',
      'commercial_property_owner_save' => 'propertyOwnerSave',
      'commercial_property_neighborhood_save' => 'propertyNeighborhoodSave',
      'commercial_property_building_search' => 'propertyBuildingSearch',
      'commercial_property_building_save' => 'propertyBuildingSave',
      'commercial_property_cadastral_check' => 'propertyCadastralCheck',
      'commercial_property_building_profile' => 'propertyBuildingProfile',
      'commercial_property_ai_write' => 'propertyAiWrite',
      'commercial_property_ai_fill' => 'propertyAiFill',
      'commercial_property_media_form' => 'propertyMediaForm',
      'commercial_property_media_draft' => 'propertyMediaDraft',
      'commercial_property_media_upload' => 'propertyMediaUpload',
      'commercial_property_media_save' => 'propertyMediaSave',
      'commercial_image_cleanup_status' => 'imageCleanupStatus',
      'commercial_image_cleanup' => 'imageCleanup',
      'commercial_property_video_config' => 'propertyVideoConfig',
      'commercial_property_video_photo' => 'propertyVideoPhoto',
      'commercial_property_video_youtube_start' => 'propertyVideoYoutubeStart',
      'commercial_property_video_youtube_chunk' => 'propertyVideoYoutubeChunk',
      'commercial_property_video_youtube_finish' => 'propertyVideoYoutubeFinish',
      'commercial_property_video_youtube_thumbnail' => 'propertyVideoYoutubeThumbnail',
      'commercial_property_detail' => 'propertyDetail',
      'commercial_highlight_options' => 'highlightOptions',
      'commercial_highlight_request' => 'requestHighlight',
      'commercial_highlight_now' => 'highlightNow',
      'commercial_highlight_cancel_request' => 'cancelHighlightRequest',
      'commercial_highlight_release' => 'releaseHighlight',
      'commercial_highlight_complete' => 'completeHighlight',
      'commercial_highlight_removed' => 'confirmHighlightRemoved',
      'commercial_highlight_portal_compare' => 'compareHighlightPortal',
      'commercial_highlight_portal_register' => 'registerHighlightPortal',
      'commercial_highlight_quotas_save' => 'saveHighlightQuotas',
      'commercial_highlight_agent_start' => 'highlightAgentStart',
      'commercial_highlight_agent_person' => 'highlightAgentPerson',
      'commercial_highlight_premium' => 'toggleHighlightPremium',
      'commercial_highlight_premium_reports' => 'highlightPremiumReports',
      'commercial_highlight_premium_report_add' => 'addHighlightPremiumReport',
      'commercial_property_change_status' => 'propertyChangeStatus',
      'commercial_property_unpublish_form' => 'propertyUnpublishForm',
      'commercial_property_publish' => 'propertyPublish',
      'commercial_property_unpublish' => 'propertyUnpublish',
      'commercial_owner_request_close' => 'ownerRequestClose',
      'commercial_sale_review_save' => 'saleReviewSave',
      'commercial_property_data_form' => 'propertyDataForm',
      'commercial_property_data_save' => 'propertyDataSave',
      'commercial_captation_quality_form' => 'captationQualityForm',
      'commercial_captation_quality_save' => 'captationQualitySave',
      'commercial_owner_notice_send' => 'ownerNoticeSend',
      'commercial_owner_notice_register' => 'ownerNoticeRegister',
      'commercial_owner_notice_report' => 'ownerNoticeReport',
      'commercial_owner_report_review' => 'ownerReportReview',
      'commercial_owner_report_approve' => 'ownerReportApprove',
      'commercial_owner_report_return' => 'ownerReportReturn',
      'commercial_owner_review_open' => 'ownerReviewOpen',
      'commercial_owner_review_done' => 'ownerReviewDone',
      'commercial_property_price_check' => 'propertyPriceCheck',
      'commercial_property_checks' => 'propertyChecks',
      'commercial_price_review_resolve' => 'priceReviewResolve',
      'commercial_price_exception_request' => 'priceExceptionRequest',
      'commercial_price_review_recalculate' => 'priceReviewRecalculate',
      'commercial_price_review_sample' => 'priceReviewSample',
      'commercial_market_samples' => 'marketSamples',
      'commercial_property_history' => 'propertyHistory',
      'commercial_property_history_pdf' => 'propertyHistoryPdf',
      'commercial_property_transfer_options' => 'propertyTransferOptions',
      'commercial_property_transfer' => 'propertyTransfer',
      'commercial_property_location_save' => 'propertyLocationSave',
      'commercial_routes_load' => 'routesLoad',
      'commercial_routes_preview' => 'routesPreview',
      'commercial_routes_save' => 'routesSave',
      'commercial_routes_history' => 'routesHistory',
      'commercial_sign_control_accept' => 'signControlAccept',
      'commercial_sign_periods' => 'signPeriods',
      'commercial_demand_map' => 'demandMap',
      'commercial_zone_save' => 'zoneSave',
      'commercial_zone_history' => 'zoneHistory',
      'commercial_property_neighborhood_assign' => 'propertyNeighborhoodAssign',
    ][$action] ?? null;
  }
}
