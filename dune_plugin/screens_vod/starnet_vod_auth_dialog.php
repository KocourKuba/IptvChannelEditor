<?php
require_once 'lib/user_input_handler.php';
require_once 'lib/user_input_handler_registry.php';

/**
 * Asks the one-time code of a media library that is authorized by a code (TV Team) and runs the action the library was
 * opened with. It is not a screen: the dialog is shown over any screen that opens the media library.
 */
class Starnet_Vod_Auth_Dialog implements User_Input_Handler
{
    const ID = 'vod_auth_dialog';

    const ACTION_APPLY_CODE = 'apply_code';
    const CONTROL_CODE = 'code';
    const PARAM_POST_ACTION = 'post_action';

    /**
     * @var Default_Dune_Plugin
     */
    private $plugin;

    /**
     * @param Default_Dune_Plugin $plugin
     */
    public function __construct(Default_Dune_Plugin $plugin)
    {
        $this->plugin = $plugin;
    }

    /**
     * @inheritDoc
     */
    public function get_handler_id()
    {
        return static::ID . '_handler';
    }

    /**
     * @param array|null $post_action run when the code is accepted
     * @param string $error why the code is asked again
     * @return array
     */
    public static function make_action($post_action = null, $error = '')
    {
        $handler = User_Input_Handler_Registry::get_instance()->get_registered_handler(static::ID);
        if (is_null($handler)) {
            hd_debug_print('auth dialog handler is not registered');
            return Action_Factory::show_title_dialog(TR::t('err_load_vod'), TR::load('vod_auth_required'));
        }

        // the params of a gui action are strings: the action is kept as json
        $params = empty($post_action) ? array() : array(self::PARAM_POST_ACTION => base64_encode(json_encode($post_action)));

        $defs = array();
        Control_Factory::add_vgap($defs, 20);
        if (!empty($error)) {
            Control_Factory::add_multiline_label($defs, TR::t('err_error'), $error, 3);
            Control_Factory::add_vgap($defs, 20);
        }

        Control_Factory::add_multiline_label($defs, '', TR::t('vod_auth_code_hint'), 3);
        Control_Factory::add_vgap($defs, 20);
        // digits from the remote: the on-screen keyboard would cover the buttons
        Control_Factory::add_text_field($defs, $handler, self::CONTROL_CODE, TR::t('vod_auth_code'),
            '', true, false, false, true, 300);
        Control_Factory::add_vgap($defs, 50);
        Control_Factory::add_close_dialog_and_apply_button($defs, $handler, self::ACTION_APPLY_CODE, TR::t('ok'), 300, $params);
        Control_Factory::add_close_dialog_button($defs, TR::t('cancel'), 300);
        Control_Factory::add_vgap($defs, 10);

        return Action_Factory::show_dialog(TR::t('vod_auth_title'), $defs, true, 1200);
    }

    /**
     * @inheritDoc
     */
    public function handle_user_input(&$user_input, &$plugin_cookies)
    {
        hd_debug_print(null, true);

        if ($user_input->control_id !== self::ACTION_APPLY_CODE) {
            return null;
        }

        $post_action = json_decode(base64_decode((string)safe_get_value($user_input, self::PARAM_POST_ACTION, '')), true);
        $code = preg_replace('/\D/', '', (string)safe_get_value($user_input, self::CONTROL_CODE, ''));
        if (strlen($code) !== 6) {
            return self::make_action($post_action, TR::load('vod_auth_code_invalid'));
        }

        $error = '';
        if (!$this->plugin->config->exchange_vod_code($code, $error)) {
            return self::make_action($post_action, $error);
        }

        // the pane of the top menu was saved without the media library
        Starnet_Epfs_Handler::expire_vod_epf();

        return is_array($post_action) ? $post_action
            : Action_Factory::show_title_dialog(TR::t('vod_auth_title'), TR::load('vod_auth_success'));
    }
}
