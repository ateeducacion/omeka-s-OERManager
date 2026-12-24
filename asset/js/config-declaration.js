/*
 * TASK-100, ADR-0043: Omeka's CKEditor on the responsible declaration, with only
 * the formats the server keeps (DeclarationHtml). Without it the field is still
 * a text area with the HTML.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var field = document.getElementById('oermanager_declaration_text');
        if (!field || !window.CKEDITOR) {
            return;
        }
        window.CKEDITOR.replace(field, {
            toolbar: [['Bold', 'Italic', '-', 'NumberedList', 'BulletedList', '-', 'Link', 'Unlink', '-', 'RemoveFormat']],
            allowedContent: 'p br strong em ul li; ol[start]; a[!href]',
            height: 320
        });
    });
}());
