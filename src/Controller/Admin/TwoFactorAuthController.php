<?php

    namespace App\Controller\Admin;

    use JiriPudil\OTP\Account\SimpleAccountDescriptor;
    use JiriPudil\OTP\OTP;
    use JiriPudil\OTP\Secret;
    use JiriPudil\OTP\TimeBasedOTP;
    use vxPHP\Application\Application;
    use vxPHP\Controller\Controller;
    use vxPHP\Http\JsonResponse;
    use vxPHP\Http\ParameterBag;
    use vxPHP\Http\Response;
    use vxWeb\Session\JWTSession;
    use vxWeb\User\SessionUserProvider;
    use vxWeb\Util\Clock;

    class TwoFactorAuthController extends Controller
    {
        const string OTP_ISSUER = 'vxWeb';
        /**
         * create a new secret for the current user and return a provisioning URI
         *
         * @throws \Throwable
         */
        protected function setup (): JsonResponse
        {
            $user = Application::getInstance()->getCurrentUser();
            $otpType = new TimeBasedOTP(clock: new Clock());
            $otp = new OTP(getenv('OTP_ISSUER') ?? self::OTP_ISSUER, $otpType);
            $secret = $otp->generateSecret();
            $account = new SimpleAccountDescriptor($user->getAttribute('email'), $secret);
            $uri = $otp->getProvisioningUri($account, 6);

            Application::getInstance()->getVxPDO()->updateRecord('admin', ['email' => $user->getAttribute('email')], ['secret' => $account->getSecret()->asBase32()]);

            // refresh session user with new secret

            new SessionUserProvider()->refreshUser($user);
            return new JsonResponse(['uri' => $uri]);
        }

        /**
         * verify and enable 2FA for an already logged-in user
         *
         * @throws \Throwable
         */
        protected function enable (): JsonResponse
        {
            try {
                $request = new ParameterBag(json_decode($this->request->getContent(), true, 512, JSON_THROW_ON_ERROR));
                $otpType = new TimeBasedOTP(clock: new Clock());
                $user = Application::getInstance()->getCurrentUser();
                $pdo = Application::getInstance()->getVxPDO();

                // user instance does not provide password, id or secret

                $row = $pdo->doPreparedQuery('SELECT * FROM admin WHERE email = ?', [$user->getAttribute('email')])->current();
                if (!$row) {
                    return new JsonResponse(['success' => false, 'message' => 'Datensatz nicht gefunden.'], Response::HTTP_NOT_FOUND);
                }
                if (!$row['secret']) {
                    return new JsonResponse(['success' => false, 'message' => 'Secret nicht gesetzt.']);
                }

                $account = new SimpleAccountDescriptor($user->getAttribute('email'), Secret::fromBase32($row['secret']));
                $otp = new OTP(self::OTP_ISSUER, $otpType);
                $success = $otp->verify($account, $request->get('code'));
                if (!$success) {
                    return new JsonResponse(['success' => false, 'message' => 'Falscher Code.'], Response::HTTP_FORBIDDEN);
                }
                $result = $pdo->updateRecord('admin', ['email' => $user->getAttribute('email')], ['two_factor_enabled' => 1]);
                if (!$result) {
                    return new JsonResponse(['success' => false, 'message' => 'Admin-Datensatz nicht gefunden.'], Response::HTTP_NOT_FOUND);
                }
                new SessionUserProvider()->refreshUser($user);
                return new JsonResponse(['success' => true, 'message' => '2-Faktor Authentifizierung aktiviert.', 'twoFactorEnabled' => true]);
            }
            catch (\Throwable $e) {
                return new JsonResponse(['success' => false, 'message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        }

        /**
         * disable 2-factor authentication for the current user
         *
         * @return JsonResponse
         * @throws \Throwable
         */
        protected function disable (): JsonResponse
        {
            try {
                $pdo = Application::getInstance()->getVxPDO();
                $user = Application::getInstance()->getCurrentUser();

                // user instance does not provide password, id or secret

                $row = $pdo->doPreparedQuery('SELECT * FROM admin WHERE email = ?', [$user->getAttribute('email')])->current();
                if (!$row) {
                    return new JsonResponse(['success' => false, 'message' => 'Datensatz nicht gefunden.'], Response::HTTP_NOT_FOUND);
                }
                if (!$row['two_factor_enabled']) {
                    return new JsonResponse(['success' => false, 'message' => '2-Faktor-Authentifizierung nicht aktiviert.']);
                }

                $pdo->updateRecord('admin', ['email' => $user->getAttribute('email')], ['two_factor_enabled' => null, 'secret' => null]);
                new SessionUserProvider()->refreshUser($user);
                return new JsonResponse(['success' => true, 'message' => '2-Faktor Authentifizierung deaktiviert.', 'twoFactorEnabled' => false]);
            }
            catch (\Throwable $e) {
                return new JsonResponse(['success' => false, 'message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        }

        /**
         * check if the provided OTP code is valid
         *
         * @return JsonResponse
         * @throws \Throwable
         */
        protected function verify (): JsonResponse
        {
            try {
                $request = new ParameterBag(json_decode($this->request->getContent(), true, 512, JSON_THROW_ON_ERROR));
                $email = $request->get('email', '');

                // since the request without a previous bearer token erased the current session, we need to re-instance the user

                $admin = new SessionUserProvider()->instanceUserByEmail($email)->setAuthenticated(true);
                $row = Application::getInstance()->getVxPDO()->doPreparedQuery("SELECT * FROM admin WHERE email = ?", [$email])->current();
                $account = new SimpleAccountDescriptor(accountName: $admin->getAttribute('email'), secret: Secret::fromBase32($row['secret']));
                $otp = new OTP(
                    self::OTP_ISSUER,
                    new TimeBasedOTP(clock: new Clock(), tolerance: 0)
                );
                $success = $otp->verify(account: $account, oneTimePassword: $request->get('code'));
                if ($success) {
                    return new JsonResponse(['success' => true, 'bearerToken' => JWTSession::createToken()]);
                }
                return new JsonResponse(['success' => false, 'message' => 'Ungültiger OTP Code.']);
            }
            catch (\Throwable $e) {
                return new JsonResponse(['success' => false, 'message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        }
    }