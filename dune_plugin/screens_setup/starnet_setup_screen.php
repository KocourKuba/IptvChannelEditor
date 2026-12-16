<?php
require_once 'lib/abstract_controls_screen.php';

///////////////////////////////////////////////////////////////////////////

class Starnet_Setup_Screen extends Abstract_Controls_Screen
{
    const ID = 'setup';

    const SETUP_ACTION_DONATE_DLG = 'donate_dlg';
    const CONTROL_INTERFACE_SCREEN = 'interface_screen';
    const CONTROL_INTERFACE_NEWUI_SCREEN = 'interface_newui_screen';
    const CONTROL_EPG_SCREEN = 'epg_screen';
    const CONTROL_PROVIDER_SCREEN = 'provider_screen';
    const CONTROL_STREAMING_SCREEN = 'streaming_screen';
    const CONTROL_EXT_SETUP_SCREEN = 'extended_setup_screen';

    ///////////////////////////////////////////////////////////////////////

    /**
     * @param MediaURL $media_url
     * @param $plugin_cookies
     * @return array
     */
    public function get_control_defs(MediaURL $media_url, &$plugin_cookies)
    {
        return $this->do_get_control_defs();
    }

    /**
     * defs for all controls on screen
     * @return array
     */
    public function do_get_control_defs()
    {
        $setting_icon = get_image_path('settings.png');

        $defs = array();
        $params = array(PARAM_RETURN_INDEX => 0);

        //////////////////////////////////////
        // Plugin name
        Control_Factory::add_vgap($defs, -10);
        Control_Factory::add_image_button($defs, $this, ACTION_PLUGIN_INFO,
            Default_Dune_Plugin::AUTHOR_LOGO,
            " v.{$this->plugin->config->plugin_info['app_version']} [{$this->plugin->config->plugin_info['app_release_date']}]",
            get_image_path('info.png'),
            Control_Factory::SCR_CONTROLS_WIDTH,
            $params);

        Control_Factory::add_vgap($defs, 16);

        Control_Factory::add_button($defs, $this, self::SETUP_ACTION_DONATE_DLG, TR::t('setup_donate_title'),
            'QR code', Control_Factory::SCR_CONTROLS_WIDTH, $params);

        //////////////////////////////////////
        // Provider settings
        Control_Factory::add_image_button($defs, $this, self::CONTROL_PROVIDER_SCREEN, TR::t('setup_provider_settings'),
            TR::t('setup_change_settings'), $setting_icon, Control_Factory::SCR_CONTROLS_WIDTH, $params);

        //////////////////////////////////////
        // Streaming settings
        Control_Factory::add_image_button($defs, $this, self::CONTROL_STREAMING_SCREEN, TR::t('setup_streaming_settings'),
            TR::t('setup_change_settings'), $setting_icon, Control_Factory::SCR_CONTROLS_WIDTH, $params);

        //////////////////////////////////////
        // Interface settings
        Control_Factory::add_image_button($defs, $this, self::CONTROL_INTERFACE_SCREEN, TR::t('setup_interface_title'),
            TR::t('setup_change_settings'), $setting_icon, Control_Factory::SCR_CONTROLS_WIDTH, $params);

        if (HD::rows_api_support()) {
            //////////////////////////////////////
            // Interface NewUI settings 4
            Control_Factory::add_image_button($defs, $this, self::CONTROL_INTERFACE_NEWUI_SCREEN, TR::t('setup_interface_newui_title'),
                TR::t('setup_change_settings'), $setting_icon, Control_Factory::SCR_CONTROLS_WIDTH, $params);
        }

        //////////////////////////////////////
        // EPG settings
        if ($this->plugin->is_json_capable() || $this->plugin->get_all_xmltv_sources()->size() !== 0) {
            Control_Factory::add_image_button($defs, $this, self::CONTROL_EPG_SCREEN, TR::t('setup_epg_settings'),
                TR::t('setup_change_settings'), $setting_icon, Control_Factory::SCR_CONTROLS_WIDTH, $params);
        }

        //////////////////////////////////////
        // Extended settings
        Control_Factory::add_image_button($defs, $this, self::CONTROL_EXT_SETUP_SCREEN,
            TR::t('setup_extended_setup'),
            TR::t('setup_change_settings'), $setting_icon, Control_Factory::SCR_CONTROLS_WIDTH, $params);

        return $defs;
    }

    public function do_donate_dialog()
    {
        try {
            hd_debug_print(null, true);
            $img_ym = get_temp_path('qr_ym.png');
            // download_file() saves the file itself and returns true/false
            Curl_Wrapper::getInstance()->download_file(Default_Dune_Plugin::RESOURCE_URL . "/QR_YM.png", $img_ym);
            $img_pp = get_temp_path('qr_pp.png');
            Curl_Wrapper::getInstance()->download_file(Default_Dune_Plugin::RESOURCE_URL . "/QR_PP.png", $img_pp);

            $defs = array();
            Control_Factory::add_vgap($defs, 50);
            Control_Factory::add_smart_label($defs, "", "<text>YooMoney</text><gap width=400/><text>PayPal</text>");
            Control_Factory::add_smart_label($defs, "", "<icon>$img_ym</icon><gap width=140/><icon>$img_pp</icon>");
            Control_Factory::add_vgap($defs, 450);

            $attrs['dialog_params'] = array('frame_style' => DIALOG_FRAME_STYLE_GLASS);
            return Action_Factory::show_dialog("QR code", $defs, true, 1150, $attrs);
        } catch (Exception $ex) {
            print_backtrace_exception($ex);
        }

        return Action_Factory::status(0);
    }

    /**
     * @inheritDoc
     */
    public function handle_user_input(&$user_input, &$plugin_cookies)
    {
        hd_debug_print(null, true);
        dump_input_handler($user_input);

        static $history_txt;

        if (empty($history_txt)) {
            $history_txt = file_get_contents(get_install_path('changelog.md'));
            $history_txt = preg_replace('/\n$/U', '', $history_txt);
        }

        switch ($user_input->control_id) {

            case GUI_EVENT_KEY_TOP_MENU:
            case GUI_EVENT_KEY_RETURN:
                return Action_Factory::close_and_run();

            case ACTION_PLUGIN_INFO:
                $defs = array();
                Control_Factory::add_multiline_label($defs, null, $history_txt, 12);
                Control_Factory::add_vgap($defs, 20);

                $text = sprintf("<gap width=%s/><icon>%s</icon><gap width=10/><icon>%s</icon><text color=%s size=small>  %s</text>",
                    1160,
                    get_image_path('page_plus_btn.png'),
                    get_image_path('page_minus_btn.png'),
                    DEF_LABEL_TEXT_COLOR_SILVER,
                    TR::load('scroll_page')
                );
                Control_Factory::add_smart_label($defs, null, $text);
                Control_Factory::add_vgap($defs, -80);

                Control_Factory::add_close_dialog_button($defs, TR::t('ok'), 250, true);
                Control_Factory::add_vgap($defs, 10);

                return Action_Factory::show_dialog(TR::t('setup_changelog'), $defs, true, 1600);

            case self::SETUP_ACTION_DONATE_DLG:
                return $this->do_donate_dialog();

            case self::CONTROL_PROVIDER_SCREEN: // show provider settings dialog
                return Action_Factory::open_folder(Starnet_Provider_Setup_Screen::make_controls_media_url_str(static::ID, $user_input->return_index),
                    TR::t('setup_provider_settings'));

            case self::CONTROL_STREAMING_SCREEN: // show streaming settings dialog
                return Action_Factory::open_folder(Starnet_Streaming_Setup_Screen::make_controls_media_url_str(static::ID, $user_input->return_index),
                    TR::t('setup_streaming_settings'));

            case self::CONTROL_INTERFACE_SCREEN: // show interface settings dialog
                return Action_Factory::open_folder(Starnet_Interface_Setup_Screen::make_controls_media_url_str(static::ID, $user_input->return_index),
                    TR::t('setup_interface_title'));

            case self::CONTROL_INTERFACE_NEWUI_SCREEN: // show interface NewUI settings dialog
                return Action_Factory::open_folder(Starnet_Interface_NewUI_Setup_Screen::make_controls_media_url_str(static::ID, $user_input->return_index),
                    TR::t('setup_interface_newui_title'));

            case self::CONTROL_EPG_SCREEN: // show epg settings dialog
                return Action_Factory::open_folder(Starnet_Epg_Setup_Screen::make_controls_media_url_str(static::ID, $user_input->return_index),
                    TR::t('setup_epg_settings'));

            case self::CONTROL_EXT_SETUP_SCREEN:
                return Action_Factory::open_folder(Starnet_Ext_Setup_Screen::make_controls_media_url_str(static::ID, $user_input->return_index),
                    TR::t('setup_extended_setup'));

            case ACTION_REFRESH_SCREEN:
            case RESET_CONTROLS_ACTION_ID:
                $sel_ndx = safe_get_member($user_input, 'initial_sel_ndx', -1);
                return Action_Factory::reset_controls($this->do_get_control_defs(), null, $sel_ndx);
        }

        return Action_Factory::reset_controls($this->do_get_control_defs());
    }
}
