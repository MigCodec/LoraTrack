const holder = document.getElementById('swagger-ui');

if (holder && window.SwaggerUIBundle) {
    window.SwaggerUIBundle({
        domNode: holder,
        url: holder.dataset.schemaUrl,
        validatorUrl: null,
        withCredentials: true,
        persistAuthorization: false,
        supportedSubmitMethods: ['get'],
    });
}
