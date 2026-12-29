<script>
$(function() {
    $('#studioIntegrationSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
});
</script>
<form class="pkp_form" id="studioIntegrationSettingsForm" method="post" action="{url router=$smarty.const.ROUTE_COMPONENT component="grid.settings.plugins.SettingsPluginGridHandler" op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
    {csrf}
    {if $installationIncomplete}
        <div class="pkp_notification" role="alert">
            <p>{$installationErrorMessage|escape}</p>
            <p><code>PLUGIN_INSTALLATION_INCOMPLETE</code></p>
        </div>
    {/if}
    {fbvFormArea id="studioIntegrationSettings" title="plugins.generic.studioIntegration.settings.title"}
        {fbvFormSection title="plugins.generic.studioIntegration.settings.studioUrl" required=true}
            {fbvElement type="text" id="studioUrl" value=$studioUrl required=true size=$fbvStyles.size.LARGE disabled=$installationIncomplete}
        {/fbvFormSection}
        {fbvFormSection title="plugins.generic.studioIntegration.settings.installationId"}
            {fbvElement type="text" id="installationId" value=$installationId size=$fbvStyles.size.LARGE disabled=$installationIncomplete}
        {/fbvFormSection}
        {fbvFormSection title="plugins.generic.studioIntegration.settings.sharedSecret"}
            {fbvElement type="text" id="sharedSecret" password=true autocomplete="new-password" value="" size=$fbvStyles.size.LARGE disabled=$installationIncomplete}
        {/fbvFormSection}
        {fbvFormSection title="plugins.generic.studioIntegration.settings.tokenTtl"}
            {fbvElement type="text" id="tokenTtl" value=$tokenTtl size=$fbvStyles.size.SMALL disabled=$installationIncomplete}
        {/fbvFormSection}
    {/fbvFormArea}
    {if !$installationIncomplete}
        {fbvFormButtons submitText="common.save" hideCancel=true}
    {/if}
</form>
