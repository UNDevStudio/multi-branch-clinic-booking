
<?php
/**
 * Appointment Booking functionality.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Create the appointment bookings database table.
 */
function mcbc_create_bookings_table() {
    global $wpdb;

    $table_name      = $wpdb->prefix . 'clinic_bookings';
    $charset_collate = $wpdb->get_charset_collate();

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $sql = "CREATE TABLE $table_name (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        doctor_id bigint(20) unsigned NOT NULL,
        branch_id bigint(20) unsigned NOT NULL,
        patient_name varchar(150) NOT NULL,
        patient_email varchar(150) NOT NULL,
        patient_phone varchar(30) NOT NULL,
        appointment_date date NOT NULL,
        appointment_time time NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'confirmed',
        created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY doctor_slot (doctor_id, appointment_date, appointment_time)
    ) $charset_collate;";

    dbDelta( $sql );
}

/**
 * Register table creation when the plugin is activated.
 */
register_activation_hook(
    dirname( __DIR__ ) . '/multi-branch-clinic-booking.php',
    'mcbc_create_bookings_table'
);

/**
 * Register the clinic booking form shortcode.
 */
function mcbc_register_booking_shortcode() {
    add_shortcode( 'clinic_booking_form', 'mcbc_render_booking_form' );
}
add_action( 'init', 'mcbc_register_booking_shortcode' );

/**
 * Validate appointment booking form data.
 *
 * @return array|WP_Error Validated booking data or validation error.
 */
function mcbc_validate_booking_submission() {

    if ( ! isset( $_POST['mcbc_submit_booking'] ) ) {
        return new WP_Error(
            'missing_submission',
            'Invalid booking request.'
        );
    }

    if ( ! isset( $_POST['mcbc_booking_nonce'] ) ) {
        return new WP_Error(
            'missing_nonce',
            'Security verification failed. Please try again.'
        );
    }

    $nonce = sanitize_text_field(
        wp_unslash( $_POST['mcbc_booking_nonce'] )
    );

    if ( ! wp_verify_nonce( $nonce, 'mcbc_book_appointment' ) ) {
        return new WP_Error(
            'invalid_nonce',
            'Security verification failed. Please refresh the page.'
        );
    }

    $doctor_id = isset( $_POST['mcbc_doctor_id'] )
        ? absint( $_POST['mcbc_doctor_id'] )
        : 0;

    $patient_name = isset( $_POST['patient_name'] )
        ? sanitize_text_field( wp_unslash( $_POST['patient_name'] ) )
        : '';

    $patient_email = isset( $_POST['patient_email'] )
        ? sanitize_email( wp_unslash( $_POST['patient_email'] ) )
        : '';

    $patient_phone = isset( $_POST['patient_phone'] )
        ? sanitize_text_field( wp_unslash( $_POST['patient_phone'] ) )
        : '';

    $appointment_date = isset( $_POST['appointment_date'] )
        ? sanitize_text_field( wp_unslash( $_POST['appointment_date'] ) )
        : '';

    $appointment_time = isset( $_POST['appointment_time'] )
        ? sanitize_text_field( wp_unslash( $_POST['appointment_time'] ) )
        : '';

    if (
        empty( $patient_name ) ||
        empty( $patient_email ) ||
        empty( $patient_phone ) ||
        empty( $appointment_date ) ||
        empty( $appointment_time ) ||
        empty( $doctor_id )
    ) {
        return new WP_Error(
            'required_fields',
            'Please complete all required fields and select a doctor.'
        );
    }

    if ( ! is_email( $patient_email ) ) {
        return new WP_Error(
            'invalid_email',
            'Please enter a valid email address.'
        );
    }

    if ( ! preg_match( '/^[0-9+\-\s()]{7,30}$/', $patient_phone ) ) {
        return new WP_Error(
            'invalid_phone',
            'Please enter a valid phone number.'
        );
    }

    $doctor = get_post( $doctor_id );

    if (
        ! $doctor ||
        'clinic_doctor' !== $doctor->post_type ||
        'publish' !== $doctor->post_status
    ) {
        return new WP_Error(
            'invalid_doctor',
            'Selected doctor is not available.'
        );
    }

    $branch_id = absint(
        get_post_meta( $doctor_id, 'doctor_branch_id', true )
    );

    $branch = get_post( $branch_id );

    if (
        ! $branch ||
        'clinic_branch' !== $branch->post_type ||
        'publish' !== $branch->post_status
    ) {
        return new WP_Error(
            'invalid_branch',
            'The selected doctor does not have a valid branch.'
        );
    }

    $date_object = DateTime::createFromFormat(
        '!Y-m-d',
        $appointment_date,
        wp_timezone()
    );

    $time_object = DateTime::createFromFormat(
        '!H:i',
        $appointment_time,
        wp_timezone()
    );

    if (
        ! $date_object ||
        $date_object->format( 'Y-m-d' ) !== $appointment_date ||
        ! $time_object ||
        $time_object->format( 'H:i' ) !== $appointment_time
    ) {
        return new WP_Error(
            'invalid_datetime',
            'Please select a valid appointment date and time.'
        );
    }

    $appointment = DateTime::createFromFormat(
        '!Y-m-d H:i',
        $appointment_date . ' ' . $appointment_time,
        wp_timezone()
    );

    $now = new DateTime( 'now', wp_timezone() );

    if ( ! $appointment || $appointment <= $now ) {
        return new WP_Error(
            'past_appointment',
            'Please select a future appointment date and time.'
        );
    }

    return array(
        'doctor_id'        => $doctor_id,
        'branch_id'        => $branch_id,
        'patient_name'     => $patient_name,
        'patient_email'    => $patient_email,
        'patient_phone'    => $patient_phone,
        'appointment_date' => $appointment_date,
        'appointment_time' => $appointment_time,
    );
}

/**
 * Check whether a doctor appointment slot is already booked.
 *
 * @param int    $doctor_id        Doctor post ID.
 * @param string $appointment_date Appointment date.
 * @param string $appointment_time Appointment time.
 * @return bool
 */
function mcbc_is_slot_booked( $doctor_id, $appointment_date, $appointment_time ) {
    global $wpdb;

    $table_name = $wpdb->prefix . 'clinic_bookings';

    $booking_id = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT id FROM $table_name
            WHERE doctor_id = %d
            AND appointment_date = %s
            AND appointment_time = %s
            AND status = 'confirmed'
            LIMIT 1",
            $doctor_id,
            $appointment_date,
            $appointment_time
        )
    );

    return ! empty( $booking_id );
}

/**
 * Save a validated appointment booking.
 *
 * @param array $booking Validated booking data.
 * @return int|WP_Error Inserted booking ID or error.
 */
function mcbc_save_booking( $booking ) {
    global $wpdb;

    $table_name = $wpdb->prefix . 'clinic_bookings';

    if (
        mcbc_is_slot_booked(
            $booking['doctor_id'],
            $booking['appointment_date'],
            $booking['appointment_time']
        )
    ) {
        return new WP_Error(
            'slot_unavailable',
            'Sorry, this appointment slot is already booked. Please select another time.'
        );
    }

    $inserted = $wpdb->insert(
        $table_name,
        array(
            'doctor_id'        => $booking['doctor_id'],
            'branch_id'        => $booking['branch_id'],
            'patient_name'     => $booking['patient_name'],
            'patient_email'    => $booking['patient_email'],
            'patient_phone'    => $booking['patient_phone'],
            'appointment_date' => $booking['appointment_date'],
            'appointment_time' => $booking['appointment_time'],
            'status'           => 'confirmed',
        ),
        array(
            '%d',
            '%d',
            '%s',
            '%s',
            '%s',
            '%s',
            '%s',
            '%s',
        )
    );

    if ( false === $inserted ) {
        return new WP_Error(
            'booking_save_failed',
            'Unable to save your booking. Please try another time.'
        );
    }

    return (int) $wpdb->insert_id;
}

/**
 * Render the appointment booking form.
 */
function mcbc_render_booking_form( $atts ) {

    $validation_message = '';

    if ( isset( $_POST['mcbc_submit_booking'] ) ) {

        $validation_result = mcbc_validate_booking_submission();

        if ( is_wp_error( $validation_result ) ) {
            $validation_message = $validation_result->get_error_message();
        
} 
else {
    $booking_result = mcbc_save_booking( $validation_result );

    if ( is_wp_error( $booking_result ) ) {
        $validation_message = $booking_result->get_error_message();
    } else {

        $booking_id = $booking_result;

        // Get doctor and branch details.
        $doctor_id = $validation_result['doctor_id'];
        $branch_id = $validation_result['branch_id'];

        $doctor_name = get_the_title( $doctor_id );
        $branch_name = get_the_title( $branch_id );

        $manager_email = get_post_meta(
            $branch_id,
            'branch_manager_email',
            true
        );

        $patient_name  = $validation_result['patient_name'];
        $patient_email = $validation_result['patient_email'];
        $appointment_date = $validation_result['appointment_date'];
        $appointment_time = $validation_result['appointment_time'];

        // Prepare patient confirmation email.
        $patient_subject = 'Appointment Booking Confirmation';

        $patient_message = "Hello {$patient_name},\n\n";
        $patient_message .= "Your appointment has been booked successfully.\n\n";
        $patient_message .= "Booking ID: {$booking_id}\n";
        $patient_message .= "Doctor: {$doctor_name}\n";
        $patient_message .= "Branch: {$branch_name}\n";
        $patient_message .= "Date: {$appointment_date}\n";
        $patient_message .= "Time: {$appointment_time}\n\n";
        $patient_message .= "Thank you for choosing HealthFirst Clinics.";

        $patient_sent = wp_mail(
            $patient_email,
            $patient_subject,
            $patient_message
        );

        // Prepare branch manager notification email.
        $manager_sent = false;

        if ( is_email( $manager_email ) ) {

            $manager_subject = 'New Clinic Appointment Booking';

            $manager_message = "Hello Branch Manager,\n\n";
            $manager_message .= "A new appointment has been booked.\n\n";
            $manager_message .= "Booking ID: {$booking_id}\n";
            $manager_message .= "Patient: {$patient_name}\n";
            $manager_message .= "Patient Email: {$patient_email}\n";
            $manager_message .= "Doctor: {$doctor_name}\n";
            $manager_message .= "Branch: {$branch_name}\n";
            $manager_message .= "Date: {$appointment_date}\n";
            $manager_message .= "Time: {$appointment_time}\n";

            $manager_sent = wp_mail(
                $manager_email,
                $manager_subject,
                $manager_message
            );
        }

        if ( $patient_sent && $manager_sent ) {
            $validation_message = 'Appointment booked successfully! Booking ID: ' . $booking_id . '. Confirmation emails sent to patient and branch manager.';
        } else {
            $validation_message = 'Appointment booked successfully! Booking ID: ' . $booking_id . '. However, one or both confirmation emails could not be sent. Please check email configuration.';
        }
    }
}


    }

    $atts = shortcode_atts(
        array(
            'doctor_id' => 0,
        ),
        $atts,
        'clinic_booking_form'
    );

    $doctor_id = absint( $atts['doctor_id'] );

    if ( ! $doctor_id && isset( $_GET['doctor_id'] ) ) {
        $doctor_id = absint( wp_unslash( $_GET['doctor_id'] ) );
    }

    ob_start();
    ?>

    <?php if ( $validation_message ) : ?>
        <div class="mcbc-booking-message">
            <?php echo esc_html( $validation_message ); ?>
        </div>
    <?php endif; ?>

    <form class="mcbc-booking-form" method="post">

        <h2>Book an Appointment</h2>

        <input
            type="hidden"
            name="mcbc_doctor_id"
            value="<?php echo esc_attr( $doctor_id ); ?>"
        >

        <p>
            <label for="mcbc_patient_name">Full Name</label>
            <input type="text" id="mcbc_patient_name" name="patient_name" required>
        </p>

        <p>
            <label for="mcbc_patient_email">Email Address</label>
            <input type="email" id="mcbc_patient_email" name="patient_email" required>
        </p>

        <p>
            <label for="mcbc_patient_phone">Phone Number</label>
            <input type="tel" id="mcbc_patient_phone" name="patient_phone" required>
        </p>

        <p>
            <label for="mcbc_appointment_date">Appointment Date</label>
            <input type="date" id="mcbc_appointment_date" name="appointment_date" required>
        </p>

        <p>
            <label for="mcbc_appointment_time">Appointment Time</label>
            <input type="time" id="mcbc_appointment_time" name="appointment_time" required>
        </p>

        <?php wp_nonce_field( 'mcbc_book_appointment', 'mcbc_booking_nonce' ); ?>

        <p>
            <button type="submit" name="mcbc_submit_booking">
                Book Appointment
            </button>
        </p>

    </form>

    <?php
    return ob_get_clean();
}
