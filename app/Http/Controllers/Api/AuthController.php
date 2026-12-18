<?php

// CONTROLADOR PARA AUTENTICACION, RECUPERACION Y NOTIFICACIONES DEL USUARIO.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordResetRequestedNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

class AuthController extends Controller
{
    // Limita los intentos de inicio de sesión para prevenir ataques de fuerza bruta.
    private const MAX_LOGIN_ATTEMPTS = 5;

    private const SUPERADMIN_SECURITY_QUESTIONS = [
        '¿Cual es el nombre de tu primera mascota?',
        '¿Cual fue tu apodo en la universidad?',
    ];

    // Valida las credenciales de una cuenta activa y solicita 2FA cuando corresponde.
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        // Normaliza el correo para evitar variaciones de mayúsculas y espacios.
        $email = mb_strtolower(trim((string) $request->email));

        // Verifica si el usuario ha excedido el número máximo de intentos fallidos.
        if ($this->loginAttempts($email) >= self::MAX_LOGIN_ATTEMPTS) {
            return $this->safeJson([
                'message' => 'Tus intentos se acabaron. Debes iniciar el proceso de recuperacion de contrasena.',
                'attempts_remaining' => 0,
                'must_recover_password' => true,
            ], 423);
        }

        // Intenta autenticar al usuario con las credenciales proporcionadas y verifica que la cuenta esté activa.
        if (! Auth::attempt([
            'email' => $email,
            'password' => $request->password,
            'activo' => true,
        ])) {
            // Incrementa el contador de intentos fallidos y calcula los intentos restantes.
            $attempts = $this->incrementLoginAttempts($email);
            $remaining = max(0, self::MAX_LOGIN_ATTEMPTS - $attempts);

            // Si no quedan intentos, se indica que el usuario debe iniciar el proceso de recuperación de contraseña.
            if ($remaining <= 0) {
                return $this->safeJson([
                    'message' => 'Tus intentos se acabaron. Debes iniciar el proceso de recuperacion de contrasena.',
                    'attempts_remaining' => 0,
                    'must_recover_password' => true,
                ], 423);
            }

            // Si aún quedan intentos, se informa al usuario cuántos le quedan antes de tener que recuperar su contraseña.
            return $this->safeJson([
                'message' => $remaining === 1
                    ? 'Credenciales incorrectas. Te queda 1 intento antes de recuperar tu contrasena.'
                    : "Credenciales incorrectas. Te quedan {$remaining} intentos.",
                'attempts_remaining' => $remaining,
                'must_recover_password' => false,
            ], 401);
        }

        // Si la autenticación es exitosa, se obtiene el usuario autenticado y se actualiza su último inicio de sesión.
        /** @var User $user */
        $user = Auth::user();
        abort_if(! $user, 401);

        // Se borran los intentos de inicio de sesión fallidos para este usuario.
        $this->clearLoginAttempts($user->email);

        // Se actualiza la fecha y hora del último inicio de sesión del usuario.
        $user->forceFill([
            'last_login_at' => now('America/Lima'),
        ])->save();

        if ($user->two_factor_secret && $user->two_factor_confirmed_at) {
            // El token temporal vincula el desafio 2FA al usuario durante cinco minutos.
            $loginToken = Str::random(60);

            // Se almacena en caché el ID del usuario asociado al token temporal para la verificación 2FA.
            cache()->put(
                '2fa_login_'.$loginToken,
                $user->id,
                now()->addMinutes(5)
            );

            // Se devuelve una respuesta indicando que se requiere el código 2FA, 
            // junto con el token temporal para completar el desafío.
            return $this->safeJson([
                'requires_2fa' => true,
                'login_token' => $loginToken,
                'message' => 'Se requiere código 2FA',
            ]);
        }

        // Si no se requiere 2FA, se eliminan los tokens existentes del usuario y se genera un nuevo token de acceso.
        $user->tokens()->delete();

        // Se crea un nuevo token de acceso para el usuario autenticado.
        $token = $user->createToken('api-token')->plainTextToken;

        // Se devuelve una respuesta JSON segura con la información del usuario, 
        // el token de acceso y los estados de cambio de contraseña y 2FA.
        return $this->safeJson([
            'user' => $user->load('profile', 'roles.permissions'),
            'token' => $token,
            'requires_password_change' => $user->requires_password_change,
            'two_factor_enabled' => ! is_null($user->two_factor_confirmed_at),
        ]);
    }

    // Inicia la recuperacion mediante preguntas para superadmin o una solicitud al superadministrador.
    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $user = User::where('email', $request->email)
            ->where('activo', true)
            ->first();

        // Si se encuentra un usuario activo con el correo proporcionado, 
        // se procede a verificar si es un superadministrador.
        if ($user) {
            if ($user->hasRole('superadmin')) {
                $configuredQuestions = $this->configuredSecurityQuestions($user);

                // Si el superadministrador tiene al menos dos preguntas de seguridad configuradas, 
                // se devuelve una respuesta indicando que debe responderlas para restablecer su contraseña.
                if (count($configuredQuestions) >= 2) {
                    return response()->json([
                        'message' => 'Responde tus preguntas de seguridad para restablecer tu contrasena.',
                        'recovery_type' => 'security_questions',
                        'email' => $user->email,
                        'questions' => $this->publicSecurityQuestions($user),
                        'requires_2fa' => $this->userHasConfirmedTwoFactor($user),
                    ]);
                }

                return response()->json([
                    'message' => 'El superadmin no tiene preguntas de seguridad configuradas. Contacta al responsable tecnico para recuperar el acceso.',
                    'recovery_type' => 'security_questions_unavailable',
                ]);
            }

            // Si el usuario no es un superadministrador, se genera un token de restablecimiento de contraseña 
            // y se notifica al superadministrador.
            $token = Str::random(60);

            DB::table('password_reset_tokens')->upsert([
                [
                    'email' => $user->email,
                    'token' => $token,
                    'created_at' => now(),
                ],
            ], ['email'], ['token', 'created_at']);

            // Se obtiene el rol de superadministrador para enviar la notificación.
            $superadminRole = Role::where('name', 'superadmin')->first();

            // Si se encuentra el rol de superadministrador, se envía una notificación a todos los usuarios con ese rol.
            if ($superadminRole) {
                Notification::send(
                    $superadminRole->users,
                    new PasswordResetRequestedNotification($user)
                );
            }
        }

        return response()->json([
            'message' => 'Si el correo existe, el superadministrador recibirá la solicitud para generar una contraseña temporal.',
        ]);
    }

    // Muestra el estado de las preguntas de seguridad sin exponer sus respuestas.
    public function securityQuestions(Request $request)
    {
        // Obtiene las preguntas de seguridad públicas del usuario autenticado.
        $questions = $this->publicSecurityQuestions($request->user());

        // Devuelve una respuesta JSON con el estado de configuración de las preguntas de seguridad y las preguntas mismas.
        return response()->json([
            'configured' => count($this->configuredSecurityQuestions($request->user())) >= 2,
            'questions' => $questions,
        ]);
    }

    // Verifica la clave actual y guarda las respuestas normalizadas como hashes.
    public function updateSecurityQuestions(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'questions' => 'required|array|size:2',
            'questions.*.answer' => 'required|string|min:2|max:255',
        ]);

        // Obtiene el usuario autenticado desde la solicitud.
        $user = $request->user();

        // Verifica si la contraseña actual proporcionada coincide con la contraseña almacenada del usuario.
        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'message' => 'La contrasena actual es incorrecta',
            ], 422);
        }

        // Normaliza y guarda las respuestas de seguridad como hashes en la base de datos.
        $questions = collect($validated['questions'])
            ->values()
            //  Mapea cada respuesta de seguridad a un arreglo que contiene la pregunta y el hash de la respuesta normalizada.
            ->map(fn (array $item, int $index): array => [
                'question' => self::SUPERADMIN_SECURITY_QUESTIONS[$index],
                'answer_hash' => Hash::make($this->normalizeSecurityAnswer($item['answer'])),
            ])
            ->values()
            ->all();

        // Guarda las preguntas de seguridad actualizadas en el usuario y persiste los cambios en la base de datos.
        $user->forceFill([
            'security_questions' => $questions,
        ])->save();

        return response()->json([
            'message' => 'Preguntas de seguridad actualizadas correctamente.',
            'configured' => true,
            'questions' => $this->publicSecurityQuestions($user->refresh()),
        ]);
    }

    // Restablece el acceso del superadmin tras validar respuestas y 2FA, si esta configurado.
    public function resetPasswordWithSecurityQuestions(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'answers' => 'required|array|size:2',
            'answers.*' => 'required|string|min:1|max:255',
            'two_factor_code' => 'nullable|string',
            'password' => 'required|min:6|confirmed',
        ]);

        // Busca al usuario activo con el correo proporcionado y verifica que tenga el rol de superadministrador.
        $user = User::where('email', $validated['email'])
            ->where('activo', true)
            ->first();

        // Si no se encuentra el usuario o no tiene el rol de superadministrador, 
        // se devuelve un error indicando que no se pudo validar la recuperación.
        if (! $user || ! $user->hasRole('superadmin')) {
            return response()->json([
                'message' => 'No se pudo validar la recuperacion de superadmin.',
            ], 422);
        }

        // Obtiene las preguntas de seguridad configuradas del superadministrador.
        $questions = $this->configuredSecurityQuestions($user);

        // Si el superadministrador no tiene al menos dos preguntas de seguridad configuradas,
        // se devuelve un error indicando que no se pueden validar las respuestas.
        if (count($questions) < 2) {
            return response()->json([
                'message' => 'El superadmin no tiene preguntas de seguridad configuradas.',
            ], 422);
        }

        // Si el superadministrador tiene 2FA configurado y confirmado, 
        // se verifica que se haya proporcionado un código de verificación válido.
        if ($this->userHasConfirmedTwoFactor($user)) {
            if (! $request->filled('two_factor_code')) {
                return response()->json([
                    'message' => 'Ingresa el codigo de verificacion de 2 pasos.',
                ], 422);
            }

            // Verifica el código de verificación de 2 pasos utilizando la biblioteca Google2FA.
            $google2fa = new Google2FA;
            $secret = Crypt::decryptString($user->two_factor_secret);

            // Si el código de verificación de 2 pasos no es válido,
            // se devuelve un error indicando que el código es inválido.
            if (! $google2fa->verifyKey($secret, $validated['two_factor_code'])) {
                return response()->json([
                    'message' => 'El codigo de verificacion de 2 pasos es invalido.',
                ], 422);
            }
        }

        // Verifica cada respuesta de seguridad proporcionada por el usuario contra los hashes almacenados en la base de datos.
        foreach (array_values($questions) as $index => $question) {
            $answer = $validated['answers'][$index] ?? null;
            $answerHash = $question['answer_hash'] ?? null;

            // Si alguna respuesta de seguridad es incorrecta, se devuelve un error indicando que una o más respuestas son incorrectas.
            if (! $answer || ! $answerHash || ! Hash::check($this->normalizeSecurityAnswer($answer), $answerHash)) {
                return response()->json([
                    'message' => 'Una o mas respuestas de seguridad son incorrectas.',
                ], 422);
            }
        }

        // Si todas las respuestas de seguridad son correctas, se procede a restablecer la contraseña del superadministrador.
        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'requires_password_change' => false,
        ])->save();

        // Se eliminan los tokens de restablecimiento de contraseña y los tokens de acceso del usuario,
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        $user->tokens()->delete();
        // Se borran los intentos de inicio de sesión fallidos para este usuario.
        $this->clearLoginAttempts($user->email);
        $user->notify(new PasswordChangedNotification($user));

        return response()->json([
            'message' => 'Contrasena restablecida correctamente. Ya puedes iniciar sesion.',
        ]);
    }

    // Emite una clave temporal, revoca los tokens y exige cambiarla al ingresar.
    public function resetPassword(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $temporaryPassword = Str::random(10);

        $user->forceFill([
            'password' => Hash::make($temporaryPassword),
            'requires_password_change' => true,
        ])->save();

        // Se eliminan los tokens de restablecimiento de contraseña y los tokens de acceso del usuario,
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        $user->tokens()->delete();
        $this->clearLoginAttempts($user->email);

        return $this->safeJson([
            'message' => 'Contraseña temporal generada correctamente. El usuario debe cambiarla en su próximo ingreso.',
            'temporary_password' => $temporaryPassword,
            'user' => $user,
        ]);
    }

    // Confirma que la API responde sin cache; no renueva el token.
    public function refresh(Request $request)
    {
        return response()
            ->json([
                'message' => 'ERP refresh disponible',
                'refreshed_at' => now('America/Lima')->toISOString(),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    // Valida la clave actual, reemplaza los tokens y notifica el cambio.
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            'password' => 'required|min:6|confirmed',
        ]);

        $user = $request->user();

        // Verifica si la contraseña actual proporcionada coincide con la contraseña almacenada del usuario.
        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'message' => 'La contraseña actual es incorrecta',
            ], 422);
        }

        // Si la contraseña actual es correcta, se procede a actualizar la contraseña del usuario con la nueva proporcionada.
        $user->forceFill([
            'password' => Hash::make($request->password),
            'requires_password_change' => false,
        ])->save();

        $user->tokens()->delete();

        $token = $user->createToken('api-token')->plainTextToken;

        $user->notify(new PasswordChangedNotification($user));

        return $this->safeJson([
            'message' => 'Contraseña cambiada correctamente',
            'user' => $user->load('profile', 'roles.permissions'),
            'token' => $token,
        ]);
    }

    // Lista las notificaciones propias, de la mas reciente a la mas antigua.
    public function notifications(Request $request)
    {
        $notifications = $request->user()
            ->notifications()
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($notification) => [
                'id' => $notification->id,
                'type' => class_basename($notification->type),
                'data' => $notification->data,
                'read_at' => $notification->read_at,
                'created_at' => $notification->created_at,
            ]);

        return response()->json([
            'notifications' => $notifications,
        ]);
    }

    // Devuelve el perfil, los roles y los permisos del usuario autenticado.
    public function user(Request $request)
    {
        return $this->safeJson([
            'user' => $request->user()->load('profile', 'roles.permissions'),
        ]);
    }

    // Marca como leida una notificacion propia.
    public function markNotificationAsRead(Request $request, $id)
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        $notification->markAsRead();

        return response()->json([
            'message' => 'Notificación marcada como leída',
        ]);
    }

    // Marca como leidas todas las notificaciones pendientes del usuario.
    public function markAllNotificationsAsRead(Request $request)
    {
        $request->user()->notifications()->whereNull('read_at')->update([
            'read_at' => now(),
        ]);

        return response()->json([
            'message' => 'Notificaciones marcadas como leídas',
        ]);
    }

    // Elimina una notificacion propia.
    public function deleteNotification(Request $request, $id)
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        $notification->delete();

        return response()->json([
            'message' => 'Notificación eliminada',
        ]);
    }

    // Crea la cuenta y su perfil, con restricciones para asignar roles privilegiados.
    public function register(Request $request)
    {
        $request->validate([
            'nombres' => 'required',
            'apellidos' => 'required',
            'email' => 'required|email|unique:users',
            'password' => 'required|min:6|confirmed',
            'role' => 'required|exists:roles,id',
        ]);

        $role = Role::findOrFail($request->role);

        // Solo los superadministradores pueden crear usuarios con roles privilegiados.
        if (! $request->user()->hasRole('superadmin') && in_array($role->name, ['superadmin', 'admin', 'contabilidad'], true)) {
            abort(403, 'Solo superadmin puede crear usuarios administradores.');
        }

        $user = User::create([
            'nombres' => $request->nombres,
            'apellidos' => $request->apellidos,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        $user->assignRole($role);

        Profile::create([
            'user_id' => $user->id,
            'telefono' => $request->telefono ?? null,
            'dni' => $request->dni ?? null,
            'cargo' => $request->cargo ?? null,
        ]);

        return $this->safeJson([
            'message' => 'Usuario creado correctamente',
            'user' => $user->loadMissing('profile', 'roles'),
        ]);
    }

    // Revoca solo el token de la sesion actual.
    public function logout(Request $request)
    {
        $lastLoginAt = $request->user()->last_login_at;

        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Sesión Cerrada Correctamente',
            'last_login_at' => $lastLoginAt,
        ]);
    }

    // Completa el acceso con un codigo 2FA o un codigo de recuperacion de un solo uso.
    public function twoFactorChallenge(Request $request)
    {
        $request->validate([
            'login_token' => 'required|string',
            'code' => 'nullable|string',
            'recovery_code' => 'nullable|string',
        ]);

        $userId = cache()->get('2fa_login_'.$request->login_token);

        if (! $userId) {
            return $this->safeJson(['message' => 'Token temporal expirado'], 422);
        }

        // Se obtiene el usuario con sus relaciones necesarias para la verificación 2FA.
        $user = User::with('profile', 'roles.permissions')->findOrFail($userId);

        $valid = false;

        // Se verifica el código 2FA si se proporcionó uno.
        if ($request->filled('code')) {
            $google2fa = new Google2FA;
            $secret = Crypt::decryptString($user->two_factor_secret);
            $valid = $google2fa->verifyKey($secret, $request->code);
        }

        // Si el código 2FA no es válido y se proporcionó un código de recuperación, se verifica si es uno de los códigos de recuperación válidos del usuario.
        if (! $valid && $request->filled('recovery_code')) {
            $codes = json_decode($user->two_factor_recovery_codes, true) ?? [];

            if (in_array($request->recovery_code, $codes, true)) {
                $valid = true;

                // Retira el codigo de recuperacion para que no pueda volver a usarse.
                $codes = array_values(array_filter(
                    $codes,
                    fn ($code) => $code !== $request->recovery_code
                ));

                $user->forceFill([
                    'two_factor_recovery_codes' => json_encode($codes),
                ])->save();
            }
        }

        if (! $valid) {
            return $this->safeJson(['message' => 'Codigo invalido'], 422);
        }

        // Se borra el token temporal de la caché para evitar reutilización.
        cache()->forget('2fa_login_'.$request->login_token);

        $user->forceFill([
            'last_login_at' => now('America/Lima'),
        ])->save();

        $user->tokens()->delete();

        $token = $user->createToken('api-token')->plainTextToken;

        return $this->safeJson([
            'user' => $user,
            'token' => $token,
            'requires_password_change' => $user->requires_password_change,
        ]);
    }

    // Serializa JSON tolerando datos UTF-8 invalidos.
    private function safeJson(array $data, int $status = 200)
    {
        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );

        return response($json === false ? '{"message":"Respuesta generada correctamente"}' : $json, $status)
            ->header('Content-Type', 'application/json');
    }

    // Devuelve las preguntas y su estado sin incluir hashes.
    private function publicSecurityQuestions(User $user): array
    {
        $storedQuestions = collect($user->security_questions ?? []);

        return collect(self::SUPERADMIN_SECURITY_QUESTIONS)
            ->map(function (string $question, int $index) use ($storedQuestions): array {
                $storedQuestion = $storedQuestions->first(
                    fn (array $item): bool => ($item['question'] ?? '') === $question
                );

                return [
                    'id' => $index,
                    'question' => $question,
                    'configured' => isset($storedQuestion['answer_hash']),
                ];
            })
            ->values()
            ->all();
    }

    // Ordena las preguntas guardadas como se esperan en la solicitud de recuperacion.
    private function configuredSecurityQuestions(User $user): array
    {
        return collect($user->security_questions ?? [])
            ->filter(fn (array $item): bool => in_array($item['question'] ?? '', self::SUPERADMIN_SECURITY_QUESTIONS, true))
            ->sortBy(fn (array $item): int => (int) array_search($item['question'], self::SUPERADMIN_SECURITY_QUESTIONS, true))
            ->values()
            ->all();
    }

    // Comprueba que el segundo factor este configurado y confirmado.
    private function userHasConfirmedTwoFactor(User $user): bool
    {
        return filled($user->two_factor_secret) && filled($user->two_factor_confirmed_at);
    }

    // Unifica espacios y mayusculas antes de guardar o verificar una respuesta.
    private function normalizeSecurityAnswer(string $answer): string
    {
        return Str::lower(preg_replace('/\s+/', ' ', trim($answer)) ?? '');
    }

    // Consulta el contador de intentos fallidos por correo.
    private function loginAttempts(string $email): int
    {
        return (int) cache()->get($this->loginAttemptsKey($email), 0);
    }

    // Persiste el nuevo contador sin vencimiento automatico.
    private function incrementLoginAttempts(string $email): int
    {
        $attempts = $this->loginAttempts($email) + 1;

        cache()->forever($this->loginAttemptsKey($email), $attempts);

        return $attempts;
    }

    // Borra el contador tras validar las credenciales o recuperar el acceso.
    private function clearLoginAttempts(string $email): void
    {
        cache()->forget($this->loginAttemptsKey($email));
    }

    // Agrupa los intentos de variantes del mismo correo normalizado.
    private function loginAttemptsKey(string $email): string
    {
        return 'login_attempts:'.sha1(mb_strtolower(trim($email)));
    }
}
