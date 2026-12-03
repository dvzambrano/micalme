<?php

namespace App\Http\Controllers;

use App\Http\ContactProtection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Throwable;

class ContactController extends Controller
{
    public function __invoke(Request $request, ContactProtection $protection): Response
    {
        if ($request->filled('website')) {
            return response('OK');
        }

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:254'],
            'subject' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
        ]);
        if ($validator->fails()) {
            return response('Revisa los campos del formulario.');
        }

        if (! $protection->verifies($request)) {
            return response('Completa la verificación de seguridad e inténtalo de nuevo.');
        }

        $recipient = config('services.contact.email') ?: config('mail.from.address');
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return response('El formulario no está disponible en este momento.');
        }

        $data = $validator->validated();
        $reservation = ContactProtection::reserve($data);
        if ($reservation === null) {
            return response('OK');
        }

        try {
            $body = "Nombre: {$data['name']}\nCorreo declarado (sin verificar): {$data['email']}\nAsunto: {$data['subject']}\n\n{$data['message']}";
            $sent = Mail::raw($body, fn (Message $message) => $message->to($recipient)->subject('[Contacto web] Nueva consulta'));
            if ($sent !== null) {
                Log::info('Contact message sent to support.');

                return response('OK');
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        Cache::forget($reservation);

        return response('No se pudo enviar la consulta. Inténtalo de nuevo más tarde.');
    }
}
