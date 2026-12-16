{{--
    core resolves notification views as core::emails.templates.{customer|admin}.{view_name}
    (EventNotificationMailable::getViewName, NotificationTemplateRenderer::getViewName).
    This path is added to the "core" view namespace by InfluencersServiceProvider and
    delegates to the package view influencers::emails.code-assigned.
--}}
@include('influencers::emails.code-assigned')
