(function initNsNewsComments() {
    if (window.nsNewsCommentsInitialized) {
        return;
    }
    if (typeof jQuery === 'undefined') {
        window.setTimeout(initNsNewsComments, 50);
        return;
    }
    window.nsNewsCommentsInitialized = true;

    jQuery(function($) {
        submitComment();
        hashValue();
        onFocusValidation();
        let $parentCommentId = '';
        replyComment();
    });

function nsNewsCommentsParseResponse(response) {
    if (typeof response === 'string') {
        try {
            return JSON.parse(response);
        } catch (e) {
            return {};
        }
    }
    return response || {};
}

function showPendingApprovalMessage() {
    var $msg = $('.tx_nsnewscomments .approvemsg');
    if (!$msg.length) {
        return;
    }
    $msg.show();
    $('html, body').stop().animate({
        scrollTop: ($msg.offset().top)
    }, 2000);
    setTimeout(function() {
        $msg.fadeOut('slow');
    }, 7000);
}

function replyComment() {
    $(document).off("click.nsNewsComments", '.tx_nsnewscomments .comment-btn.reply');
    $(document).on("click.nsNewsComments", '.tx_nsnewscomments .comment-btn.reply', function(event) {
        var parentCommentId = $(this).parent().attr('id');
        $('#'+ parentCommentId + ' .comment-btn.reply').hide();
    });
}

// Scroll to paramlink
function hashValue() {
    // get hash value
    var hash = window.location.hash;
    // now scroll to element with that id
    if (hash != '') {
        $('html, body').stop().animate({
            scrollTop: ($(hash).offset().top)
        }, 2000);
    }
}

// Submit form using ajax
function submitComment() {

    // Submit comment
    $(document).off('submit.nsNewsComments', '.tx_nsnewscomments #comment-form');
    $(document).on('submit.nsNewsComments', '.tx_nsnewscomments #comment-form', function(event) {
        event.preventDefault();
        var captcha = $('.tx_nsnewscomments #nsnewscomments-captcha').val();
        var ajaxURL = $(this).attr('action');
        var datatype = $('.tx_nsnewscomments #dataType').val();
        if (validateField()) {
            $.ajax({
                type: 'POST',
                url: ajaxURL,
                dataType: datatype,
                cache:true,
                data: $(this).serialize(),
                beforeSend: function() {
                    $('.tx_nsnewscomments #submit').attr('disabled', true);
                    $('.tx_nsnewscomments #submit').css('cursor', 'default');
                },
                success: function(response) {
                    var parsedResponse = nsNewsCommentsParseResponse(response);
                    if (parsedResponse.error === 'csrf') {
                        alert('Your session expired. Please reload the page and try again.');
                        window.location.reload();
                        return;
                    }
                    if (parsedResponse.error === 'captcha') {
                        showCaptchaError();
                        return;
                    }
                    if (parsedResponse.error === 'validation') {
                        showValidationErrors(parsedResponse.fields);
                        return;
                    }
                    if (parsedResponse.status === 'pending') {
                        showPendingApprovalMessage();
                        return;
                    }
                    // GET HTML for comment list (strip captcha imgs so AJAX parse does not regenerate sessions)
                    $.get(location.href, function (html) {
                        html = String(html).replace(
                            /(<img\b[^>]*\bsrc=["'])[^"']*(?:captcha\.php|eID=ns_news_comments_captcha)[^"']*/gi,
                            '$1'
                        );
                        $(".tx_nsnewscomments #comments-list").html($('<div>').append($.parseHTML(html)).find('.tx_nsnewscomments #comments-list').children());
                        $.each(parsedResponse, function(key, val) {
                            if (val.parentId == '') {
                                $('.tx_nsnewscomments .thanksmsg').show();
                                $('html, body').stop().animate({
                                    scrollTop: ($('.tx_nsnewscomments .thanksmsg').offset().top)
                                }, 2000);
                                setTimeout(function() {
                                    $('.tx_nsnewscomments .thanksmsg').fadeOut("slow");
                                }, 7000);
                            } else {
                                $('.tx_nsnewscomments .thanksmsg-' + val.parentId).show();
                                $('html, body').stop().animate({
                                    scrollTop: ($('.tx_nsnewscomments .thanksmsg-' + val.parentId).offset().top)
                                }, 2000);
                                setTimeout(function() {
                                    $('.tx_nsnewscomments .thanksmsg-' + val.parentId).fadeOut("slow");
                                }, 7000);
                                $('.tx_nsnewscomments #comments-' + val.parentId).fadeIn('slow');
                                $('.tx_nsnewscomments #parentId').val('');
                            }
                        });
                    }).fail(function (jqXHR) {
                        alert("Error: " + jqXHR.status + " " + jqXHR.statusText);
                    });
                    },
                    error: function(jqXHR, textStatus, errorThrown) {
                        var parsedResponse = nsNewsCommentsParseResponse(jqXHR.responseText);
                        if (parsedResponse.error === 'csrf') {
                            alert('Your session expired. Please reload the page and try again.');
                            window.location.reload();
                            return;
                        }
                        if (parsedResponse.error === 'captcha') {
                            showCaptchaError();
                            return;
                        }
                        if (parsedResponse.error === 'validation') {
                            showValidationErrors(parsedResponse.fields);
                            return;
                        }
                        alert(textStatus + " " + errorThrown);
                    },
                    complete: function(jqXHR) {
                        $('.tx_nsnewscomments #submit').attr('disabled', false);
                        $('.tx_nsnewscomments #submit').css('cursor', 'pointer');
                        var parsedResponse = nsNewsCommentsParseResponse(jqXHR.responseText);
                        if (parsedResponse.error === 'csrf' || parsedResponse.error === 'captcha') {
                            if (parsedResponse.error === 'captcha') {
                                showCaptchaError();
                            }
                            return;
                        }
                        if (parsedResponse.error === 'validation') {
                            showValidationErrors(parsedResponse.fields);
                            return;
                        }
                        if (jqXHR.status >= 400) {
                            return;
                        }
                        $('.tx_nsnewscomments #comment-form')[0].reset();
                        addForm();
                        if ($('.tx_nsnewscomments #nsnewscomments-captchaimg').length) {
                            refreshCaptcha();
                        }
                    },
                });
        }
        return false;
    });

    // Reply form
    $(document).off("click.nsNewsComments", '.tx_nsnewscomments .reply');
    $(document).on("click.nsNewsComments", '.tx_nsnewscomments .reply', function(event) {
        var parentCommentId = $(this).parent().attr('id');
        var $active = $('.tx_nsnewscomments .active-comment-form');
        var commentHTML = $active.html();
        $active.find('.comment-form')[0].reset();
        $active.html('');
        $active.removeClass('active-comment-form');
        $(this).parent().parent().parent().parent().find('#reply-form-' + parentCommentId).append(commentHTML);
        $(this).parent().parent().parent().parent().find('#reply-form-' + parentCommentId).addClass('active-comment-form');
        $('#comment-form-close-btn').show();
        removeDefaultValidation();

        // Scroll to form position
        $('html, body').stop().animate({
            scrollTop: ($('.tx_nsnewscomments #reply-form-' + parentCommentId).offset().top)
        }, 1000);

        // Set hidden parentId
        $('.tx_nsnewscomments #parentId').val(parentCommentId);
        onFocusValidation();
    });

    // Close form
    $(document).off("click.nsNewsComments", ".tx_nsnewscomments #comment-form-close-btn");
    $(document).on("click.nsNewsComments", ".tx_nsnewscomments #comment-form-close-btn", function(event) {
        var parentCommentIdClose = $('.tx_nsnewscomments #parentId').val();
        $('#'+ parentCommentIdClose + ' .comment-btn.reply').show();
        addForm();
    });
}

// Open form on close button click
function addForm() {
    var $active = $('.tx_nsnewscomments .active-comment-form');
    var commentHTML = $active.html();
    $active.html('');
    $active.removeClass('active-comment-form');
    $('.tx_nsnewscomments #form-comment-view').html(commentHTML);
    $('.tx_nsnewscomments #form-comment-view').addClass('active-comment-form');
    $('.tx_nsnewscomments #comment-form-close-btn').hide();
    $('.tx_nsnewscomments #parentId').val('');
    removeDefaultValidation();
    onFocusValidation();
}

// Custom Validation 
function validateField() {
    var flag = 1;
    var elementObj;
    var captcha = document.getElementById("nsnewscomments-captcha");
    var terms = document.getElementsByName('tx_nsnewscomments_newscomment[newComment][terms]').length;

    if (!$.trim($('.tx_nsnewscomments #name').val())) {
        $(".tx_nsnewscomments #name").parent().addClass('has-error');
        $('.tx_nsnewscomments #name_error').show();
        var flag = 0;
    } else {
        if (!validateName($('.tx_nsnewscomments #name').val())) {
            $(".tx_nsnewscomments #name_error_msg").show();
            $(".tx_nsnewscomments #name_error").hide();
            $(".tx_nsnewscomments #name").parent().addClass('has-error');
            var flag = 0;
        } else {
            $(".tx_nsnewscomments #name").parent().removeClass('has-error');
            $(".tx_nsnewscomments #name_error_msg").hide();
            $(".tx_nsnewscomments #name_error").hide();
        }
    }

    if (!$.trim($('.tx_nsnewscomments #email').val())) {
        $(".tx_nsnewscomments #email").parent().addClass('has-error');
        $(".tx_nsnewscomments #email_error").show();
        $(".tx_nsnewscomments #email_error_msg").hide();
        var flag = 0;
    } else {
        if (!validateEmail($('.tx_nsnewscomments #email').val())) {
            $(".tx_nsnewscomments #email_error_msg").show();
            $(".tx_nsnewscomments #email_error").hide();
            $(".tx_nsnewscomments #email").parent().addClass('has-error');
            var flag = 0;
        } else {
            $(".tx_nsnewscomments #email").parent().removeClass('has-error');
        }
    }

    if (!$('.tx_nsnewscomments #comment').val()) {
        $(".tx_nsnewscomments #comment").parent().addClass('has-error');
        $(".tx_nsnewscomments #comment_error").show();
        var flag = 0;
    } else {
        var length = $.trim($(".tx_nsnewscomments #comment").val()).length;
        if (length == 0) {
            $(".tx_nsnewscomments #comment_error").show();
            $(".tx_nsnewscomments #comment").parent().addClass('has-error');
            var flag = 0;
        } else {
            $(".tx_nsnewscomments #comment").parent().removeClass('has-error'); // remove it
        }
    }

    if(captcha){
        if (!$('.tx_nsnewscomments #nsnewscomments-captcha').val()) {
            $(".tx_nsnewscomments #nsnewscomments-captcha").parent().addClass('has-error');
            $(".tx_nsnewscomments #nsnewscomments-captcha_error").show();
            $(".tx_nsnewscomments #nsnewscomments-captcha_valid_error").hide();
            var flag = 0;
        } else {
            // Server-side createAction validates the captcha session; client only checks non-empty.
            $(".tx_nsnewscomments #nsnewscomments-captcha").parent().removeClass('has-error');
            $(".tx_nsnewscomments #nsnewscomments-captcha_valid_error").hide();
            $(".tx_nsnewscomments #nsnewscomments-captcha_error").hide();
        }
    }

    if (terms) {
        if ( !$('.tx_nsnewscomments input[name="tx_nsnewscomments_newscomment[newComment][terms]"]:checked').length ) {
            $(".tx_nsnewscomments #terms").closest('.ns-form-group').addClass('has-error');
            $(".tx_nsnewscomments #terms_error").show();
            var flag = 0;
        } else {
            $(".tx_nsnewscomments #terms").closest('.ns-form-group').removeClass('has-error');
            $(".tx_nsnewscomments #terms_error").hide();
        }
    }

    if (flag == 1) {
        return true;
    }
}

function showValidationErrors(fields) {
    fields = fields && fields.length ? fields : ['username', 'usermail', 'description'];
    if (fields.indexOf('username') !== -1) {
        $('.tx_nsnewscomments #name').parent().addClass('has-error');
        $('.tx_nsnewscomments #name_error').show();
    }
    if (fields.indexOf('usermail') !== -1) {
        $('.tx_nsnewscomments #email').parent().addClass('has-error');
        $('.tx_nsnewscomments #email_error').show();
        $('.tx_nsnewscomments #email_error_msg').hide();
    }
    if (fields.indexOf('description') !== -1) {
        $('.tx_nsnewscomments #comment').parent().addClass('has-error');
        $('.tx_nsnewscomments #comment_error').show();
    }
    if (fields.indexOf('terms') !== -1) {
        $('.tx_nsnewscomments #terms').closest('.ns-form-group').addClass('has-error');
        $('.tx_nsnewscomments #terms_error').show();
    }
}

function showCaptchaError() {
    if (!$('.tx_nsnewscomments #nsnewscomments-captcha').length) {
        return;
    }
    $('.tx_nsnewscomments #nsnewscomments-captcha').parent().addClass('has-error');
    $('.tx_nsnewscomments #nsnewscomments-captcha_valid_error').show();
    $('.tx_nsnewscomments #nsnewscomments-captcha_error').hide();
    refreshCaptcha();
}

// Custom validation for onfocus
function onFocusValidation() {

    $(".tx_nsnewscomments #name").focusout(function() {
        elementObj = $(this);
        if ($.trim(elementObj.val()) != '') {
            if (!validateName($('.tx_nsnewscomments #name').val())) {
                $(".tx_nsnewscomments #name_error_msg").show();
                $(".tx_nsnewscomments #name_error").hide();
                $(".tx_nsnewscomments #name").parent().addClass('has-error');
                var flag = 0;
            } else {
                elementObj.parent().removeClass('has-error');
                $(".tx_nsnewscomments #name_error_msg").hide();
                $(".tx_nsnewscomments #name_error").hide();
            }
        } else {
            $(".tx_nsnewscomments #name").parent().addClass('has-error');
            $(".tx_nsnewscomments #name_error").show();
            $(".tx_nsnewscomments #name_error_msg").hide();
        }
    });

    $(".tx_nsnewscomments #email").focusout(function() {
        elementObj = $(this);
        if ($.trim(elementObj.val()) != '') {
            if (!validateEmail($('.tx_nsnewscomments #email').val())) {
                $(".tx_nsnewscomments #email_error_msg").show();
                $(".tx_nsnewscomments #email_error").hide();
                $(".tx_nsnewscomments #email").parent().addClass('has-error');
                var flag = 0;
            } else {
                elementObj.parent().removeClass('has-error');
                $(".tx_nsnewscomments #email_error_msg").hide();
                $(".tx_nsnewscomments #email_error").hide();
            }
        } else {
            $(".tx_nsnewscomments #email").parent().addClass('has-error');
            $(".tx_nsnewscomments #email_error").show();
            $(".tx_nsnewscomments #email_error_msg").hide();
        }
    });

    $(".tx_nsnewscomments #comment").focusout(function() {
        elementObj = $(this);
        if (elementObj.val() != '') {
            var length = $.trim($(".tx_nsnewscomments #comment").val()).length;
            if (length == 0) {
                $(".tx_nsnewscomments #comment_error").show();
                $(".tx_nsnewscomments #comment").parent().addClass('has-error');
                var flag = 0;
            } else {
                $(".tx_nsnewscomments #comment").parent().removeClass('has-error'); // remove it
                $(".tx_nsnewscomments #comment_error").hide();
            }

        } else {
            $(".tx_nsnewscomments #comment").parent().addClass('has-error');
            $(".tx_nsnewscomments #comment_error").show();
        }
    });

    $(".tx_nsnewscomments #nsnewscomments-captcha").focusout(function() {
        elementObj = $(this);
        if (elementObj.val() != '') {
            var length = $.trim($(".tx_nsnewscomments #nsnewscomments-captcha").val()).length;
            if (length == 0) {
                $(".tx_nsnewscomments #nsnewscomments-captcha_error").show();
                $(".tx_nsnewscomments #nsnewscomments-captcha").parent().addClass('has-error');
                var flag = 0;
            } else {
                $(".tx_nsnewscomments #nsnewscomments-captcha").parent().removeClass('has-error'); // remove it
                $(".tx_nsnewscomments #nsnewscomments-captcha_error").hide();
                $(".tx_nsnewscomments #nsnewscomments-captcha_valid_error").hide();
            }
        } else {
            $(".tx_nsnewscomments #nsnewscomments-captcha").parent().addClass('has-error');
            $(".tx_nsnewscomments #nsnewscomments-captcha_error").show();
        }
    });

    $('.tx_nsnewscomments input[name="tx_nsnewscomments_newscomment[newComment][terms]"]').on('change', function(){
        if ( !$('.tx_nsnewscomments input[name="tx_nsnewscomments_newscomment[newComment][terms]"]:checked').length ) {
            $(".tx_nsnewscomments #terms").closest('.ns-form-group').addClass('has-error');
            $(".tx_nsnewscomments #terms_error").show();
            var flag = 0;
        } else {
            $(".tx_nsnewscomments #terms").closest('.ns-form-group').removeClass('has-error');
            $(".tx_nsnewscomments #terms_error").hide();
        }
    });

}

// Remove Default Validation in reply form
function removeDefaultValidation() {
    $(".tx_nsnewscomments #name").parent().removeClass('has-error'); // remove it
    $(".tx_nsnewscomments #name_error").hide();
    $(".tx_nsnewscomments #name_error_msg").hide();

    $(".tx_nsnewscomments #email").parent().removeClass('has-error');
    $(".tx_nsnewscomments #email_error").hide();
    $(".tx_nsnewscomments #email_error_msg").hide();

    $(".tx_nsnewscomments #comment").parent().removeClass('has-error');
    $(".tx_nsnewscomments #comment_error").hide();

    $(".tx_nsnewscomments #nsnewscomments-captcha").parent().removeClass('has-error');
    $(".tx_nsnewscomments #nsnewscomments-captcha_error").hide();
    $(".tx_nsnewscomments #nsnewscomments-captcha_valid_error").hide();
}

// Validate Email field
function validateEmail($email) {
    var emailReg = /^([\w-\.]+@([\w-]+\.)+[\w-]{2,4})?$/;
    return emailReg.test($email);
}

// Validate Name field
function validateName($name) {
    var nameReg = /[^0-9]/g;
    return nameReg.test($name);
}

// Refresh Captcha — keep eID query params; only bump cache-buster
function refreshCaptcha() {
    var img = document.getElementById('nsnewscomments-captchaimg');
    if (!img || !img.src) {
        return;
    }
    try {
        var url = new URL(img.src, window.location.href);
        url.searchParams.set('r', String(Math.random() * 1000));
        url.searchParams.delete('rand');
        img.src = url.toString();
    } catch (e) {
        img.src = img.src.replace(/([?&])(r|rand)=[^&]*/, '$1r=' + (Math.random() * 1000));
    }
}

    $(document).off('click.nsNewsCommentsCaptcha', '.tx_nsnewscomments .captchaLink');
    $(document).on('click.nsNewsCommentsCaptcha', '.tx_nsnewscomments .captchaLink', function (event) {
        event.preventDefault();
        refreshCaptcha();
    });
})();