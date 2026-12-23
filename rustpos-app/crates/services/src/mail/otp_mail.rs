//! `App\Mail\OtpMail`.

use laravel::mail::{Mailable, Message};
use laravel::view::{data, view};

#[derive(Clone, Debug)]
pub struct OtpMail {
    pub otp: String,
    /// `login`, `forgot_password`, or anything else that needs a code.
    pub purpose: String,
    pub expires_in_minutes: i64,
}

impl Mailable for OtpMail {
    fn build(&self) -> laravel::Result<Message> {
        let subject = match self.purpose.as_str() {
            "forgot_password" => "Your password reset code",
            "login" => "Your login verification code",
            _ => "Your verification code",
        };
        let data = data! {
            otp => self.otp,
            purpose => self.purpose,
            expires_in_minutes => self.expires_in_minutes,
        };

        Ok(Message::new().subject(subject).view(view("services::emails.otp", data)))
    }
}
