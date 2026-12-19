<?php
/* Load environment, vendor and init DB connection $mysqli */
require __DIR__.'/func.inc.php';
$swlib->start_ob(false,true,$GLOBALS['Content-Encoding']);
session_start();

if(!ValidateUser()){
  logon_redirect();
  header('Location: index.php?msg=' . urlencode((string) $GLOBALS['error_access_denied'])); exit;
}
if(is_null($license)){
    header('Location: settings_lisence.php'); exit;
}

/* MOUNT POINT 1: shell start */

$pageContent = isset($renderPage) ? $renderPage($mysqli, $mail_conf ?? []) : '';

$msg = new msg();
if(isset($_GET['msg']) AND strlen((string) $_GET['msg']))
$msg->info($swlib->prepareHTMLoutput($_GET['msg']));
if(isset($_GET['error']) AND strlen((string) $_GET['error']))
$msg->error($swlib->prepareHTMLoutput($_GET['error']));
?><!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "https://www.w3.org/TR/html4/loose.dtd">
<html lang="no">
<head>
  <title>Easy Webshop - <?php echo date('d/m/Y'); ?></title>
  <meta http-equiv="Content-Type" content="text/html; charset=utf-8" charset="utf-8">
  <script language="JavaScript" type="text/javascript" src="./easywebshop.js.php"></script>
  <link rel="STYLESHEET" type="text/css" href="./easycms.css.php">
  <link rel="STYLESHEET" type="text/css" href="./easywebshop.css.php">
  <link rel="STYLESHEET" type="text/css" href="/gdpr-portal/tailwind-scoped.css?1">
  <style>
  </style>
<?php
/* MOUNT POINT 2: header */
?>
</head>

<body>
<table border="0" cellpadding="0" cellspacing="0" width="100%" id="maintable">
  <tr>
    <td valign="top">
      <table border="0" cellpadding="0" cellspacing="0" width="100%">
        <tr>
          <td width="455" style="background-color:#028E47;"><img src="<?=$sw_dp_img?>images/<?=$settings['admin_gfx_path']?>/ews_01.gif" width="455" height="67" alt=""></td>
          <td class="menutr" valign="top">&nbsp;</td>
        </tr>
      </table>

      <table border="0" cellpadding="0" cellspacing="0" width="100%" height="100%">
        <tr>
          <td width="160" valign="top" class="menu">
            <img src="<?=$sw_dp_img?>images/<?=$settings['admin_gfx_path']?>/ews_03.gif" width="159" height="50" alt="" class="block">
            <table border="0" width="159" cellpadding="0" cellspacing="0" class="left-menu">
              <tr>
                <td valign="top">
                  <div align="right"><?php include './php.inc/side/inc_side_settings.inc'; ?></div>
                </td>
              </tr>
            </table>

          </td>
          <td width="100%" valign="top">

            <?php
            $inc_top="10";
            include './php.inc/top/inc_top.inc';
            $inc_sub_settings="2";
            include './php.inc/sub/inc_sub_settings.inc';
            $msg->display();
            ?>

            <?php
                /* MOUNT POINT 3: the page */
                echo $pageContent;
            ?>

          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
<?php include './php.inc/help/inc_help_layer.inc'; ?>
<?php
/* MOUNT POINT 4: the footer */
?>
<?php include './php.inc/body/inc_body_end.inc'; ?>
</body>
</html>
<?php
$swlib->end_ob('text/html');
?>
