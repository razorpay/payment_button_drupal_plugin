<?php

namespace Drupal\payment_button_drupal_plugin\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Database\Database;
use Drupal\payment_button_drupal_plugin\SecretCrypto;

/**
 * Provide settings for Payment Button plugin.
 */
class Settings extends FormBase {

  /**
   * {@inheritdoc}
   */
  
  public function getFormId() {
    return 'payment_plugin_setting_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $user = \Drupal::currentUser()->id();
    $query = \Drupal::database();
    $result = $query->select('user_auth','user')
                    ->fields('user', ['key_id'])
                    ->condition('user.user_id', $user)
                    ->execute()->fetchObject();

    $form['key_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Enter the Key Id'),
      '#default_value' => $result ? $result->key_id : '',
    ];
    $form['key_secret'] = array(
        '#type' => 'password',
        '#title' => $this->t('Enter the key_secret'),
        '#description' => $this->t('Leave blank to keep the existing secret.'),
        '#required' => !$result,
        '#attributes' => ['autocomplete' => 'new-password'],
      );
      $form['submit'] = array(
        '#type' => 'submit',
        '#value' => $this
          ->t('Save Changes'),
      );
    return $form;
  }
 /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValues();
    $user = \Drupal::currentUser()->id();
    
    $query = \Drupal::database();
    $result = $query->select('user_auth','user')
                    ->fields('user', ['user_id',])
                    ->condition('user.user_id', $user)
                    ->execute()->fetchAll(\PDO::FETCH_OBJ);
    $data = '';

    foreach($result as $row){
      $data = $row->user_id;
    
      
    }
   
    if($data == $user && $data !=null){
      
          $fields = ['key_id' => $values['key_id']];
          if (isset($values['key_secret']) && $values['key_secret'] !== '') {
            try {
              $fields['key_secret'] = SecretCrypto::encrypt($values['key_secret']);
            }
            catch (\Exception $e) {
              \Drupal::messenger()->addMessage($this->t('RAZORPAY ERROR: The API secret could not be stored securely and was not saved. @message', ['@message' => $e->getMessage()]), 'error');
              return;
            }
          }
          try {
            \Drupal::database()->update('user_auth')
              ->fields($fields)
              ->condition('user_id', $user)
              ->execute();
          }
          catch (\Exception $e) {
            \Drupal::logger('payment_button_drupal_plugin')->error('Saving Razorpay credentials failed (@type).', ['@type' => get_class($e)]);
            \Drupal::messenger()->addMessage($this->t('RAZORPAY ERROR: Settings could not be saved. If you recently updated this module, run database updates (visit update.php or run drush updatedb) and try again.'), 'error');
            return;
          }
          \Drupal::messenger()->addMessage(t('Payment buttton settings are updated successfully'), 'status');
    }else{

          try {
            $encrypted_secret = SecretCrypto::encrypt($values['key_secret']);
          }
          catch (\Exception $e) {
            \Drupal::messenger()->addMessage($this->t('RAZORPAY ERROR: The API secret could not be stored securely and was not saved. @message', ['@message' => $e->getMessage()]), 'error');
            return;
          }
          try {
            $query->insert('user_auth')->fields([
              'user_id' => $user,
              'key_id' => $values['key_id'],
              'key_secret' => $encrypted_secret,
            ])->execute();
          }
          catch (\Exception $e) {
            \Drupal::logger('payment_button_drupal_plugin')->error('Saving Razorpay credentials failed (@type).', ['@type' => get_class($e)]);
            \Drupal::messenger()->addMessage($this->t('RAZORPAY ERROR: Settings could not be saved. If you recently updated this module, run database updates (visit update.php or run drush updatedb) and try again.'), 'error');
            return;
          }

          \Drupal::messenger()->addMessage(t('Payment buttton settings are saved successfully!'), 'status');
    }
    
  }


}
